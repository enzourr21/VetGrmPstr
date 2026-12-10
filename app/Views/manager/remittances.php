<?php
require __DIR__ . '/_nav.php';
$q = $searchQuery ?? '';
$stFilter = $statusFilter ?? 'all';
$isManagerOperator = !empty($isManagerOperator);
$empId = (int)($empId ?? 0);
$actorUserId = (int)($actorUserId ?? 0);
$batches = $remittanceBatches ?? [];
$postActionPrefix = (!empty($isSuper) && !empty($_SERVER['REQUEST_URI']) && str_contains((string)$_SERVER['REQUEST_URI'], '/manager/units/'))
    ? '/manager/units/' . (int)$unitId . '/remittances'
    : '/manager/remittances';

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

$receptionistReceiptMeta = static function (array $alloc): array {
    if (!empty($alloc['is_historically_closed'])) {
        return ['label' => 'Closed (Legacy)', 'badge' => 'neutral'];
    }
    if (!empty($alloc['receptionist_received'])) {
        return ['label' => 'Received', 'badge' => 'ok'];
    }
    return ['label' => 'Not received', 'badge' => 'warn'];
};

$managerReceiptMeta = static function (array $alloc): array {
    if (!empty($alloc['is_historically_closed'])) {
        return ['label' => 'Closed (Legacy)', 'badge' => 'neutral', 'state' => 'legacy_closed'];
    }
    if (!empty($alloc['manager_received'])) {
        return ['label' => 'Received', 'badge' => 'ok', 'state' => 'received'];
    }
    return ['label' => 'Not received', 'badge' => 'warn', 'state' => 'not_received'];
};
?>

<div class="page-head">
  <div>
    <h1>COD Remittances</h1>
  </div>
  <?php if (!$isManagerOperator): ?>
    <span class="status info" title="Operational COD remittance receipt acknowledgment requires an active Pet Store Business Manager employee assignment.">Administrative Oversight Mode (Read-Only)</span>
  <?php endif; ?>
</div>

<section class="card" style="margin-bottom: 1.5rem; padding: 1rem 1.25rem;">
  <form method="get" action="/manager/remittances" class="row" style="gap: 0.75rem; align-items: flex-end; flex-wrap: wrap;">
    <?php if (!empty($isSuper)): ?>
      <input type="hidden" name="unit_id" value="<?= (int)$unitId ?>">
    <?php endif; ?>

    <div class="field" style="margin: 0; min-width: 240px; flex: 1;">
      <div class="search-input-wrap">
        <svg class="search-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
          <circle cx="11" cy="11" r="8"></circle>
          <line x1="21" y1="21" x2="16.65" y2="16.65"></line>
        </svg>
        <input id="bm-remit-search" type="search" name="q" value="<?= e($q) ?>" aria-label="Search remittances" placeholder="Search RMT-..., Courier Name, or #ORD-..." class="search-input">
      </div>
    </div>

    <div class="field" style="margin: 0; width: 200px;">
      <label for="bm-remit-status" class="caption" style="display: block; margin-bottom: 0.25rem;">Receipt Status</label>
      <select id="bm-remit-status" name="status" onchange="this.form.submit()" style="width: 100%;">
        <option value="all" <?= $stFilter === 'all' ? 'selected' : '' ?>>All Batches</option>
        <option value="not_received" <?= $stFilter === 'not_received' ? 'selected' : '' ?>>Not received</option>
        <option value="received" <?= $stFilter === 'received' ? 'selected' : '' ?>>Received</option>
        <option value="legacy_closed" <?= $stFilter === 'legacy_closed' ? 'selected' : '' ?>>Closed (Legacy)</option>
      </select>
    </div>
  </form>
</section>

<?php if (empty($batches)): ?>
  <section class="card">
    <div class="empty">
      No courier COD remittance batches found<?= $q !== '' ? ' matching "' . e($q) . '"' : '' ?>.
    </div>
  </section>
<?php else: ?>
  <div style="display: grid; gap: 1.5rem; margin-bottom: 2rem;">
    <?php foreach ($batches as $batch): ?>
      <?php
      $remitId = (int)$batch['remittance_id'];
      $bMeta = $batchReceiptMeta($batch);
      $courierEmpId = (int)$batch['courier_employee_id'];
      $courierUserId = (int)($batch['courier_user_account_id'] ?? 0);
      $allocations = $batch['allocations'] ?? [];
      $totalAllocs = (int)($batch['allocation_count'] ?? count($allocations));
      $mgrReceivedCount = (int)($batch['manager_received_count'] ?? 0);
      $isBatchHistClosed = !empty($batch['is_historically_closed']);
      $submittedTs = strtotime((string)$batch['submitted_at']);
      $submittedLabel = $submittedTs !== false ? date('M j, Y · g:i A', $submittedTs) . ' UTC' : (string)$batch['submitted_at'];
      ?>
      <section class="card" id="bm-remittance-batch-<?= $remitId ?>" style="padding: 1.25rem;">
        <div class="row" style="justify-content: space-between; align-items: flex-start; gap: 1rem; flex-wrap: wrap; padding-bottom: 1rem; border-bottom: 1px solid var(--color-border, #e5e7eb); margin-bottom: 1rem;">
          <div>
            <div style="display: flex; align-items: center; gap: 0.65rem; flex-wrap: wrap;">
              <h2 style="margin: 0; font-size: 1.15rem; font-family: var(--font-mono, monospace);">
                <?= e((string)$batch['remittance_reference']) ?>
              </h2>
              <span class="status <?= e($bMeta['badge']) ?>"><?= e($bMeta['label']) ?></span>
            </div>
            <div class="caption muted" style="margin-top: 0.35rem; display: flex; gap: 0.75rem; flex-wrap: wrap;">
              <span>Courier: <strong><?= e((string)$batch['courier_name']) ?></strong></span>
              <span aria-hidden="true">&middot;</span>
              <span class="tabular"><?= e($submittedLabel) ?></span>
              <?php if (!$isBatchHistClosed && $totalAllocs > 1): ?>
                <span aria-hidden="true">&middot;</span>
                <span class="tabular"><?= $mgrReceivedCount ?> of <?= $totalAllocs ?> received</span>
              <?php endif; ?>
            </div>
            <?php if (!empty($batch['notes'])): ?>
              <div class="caption muted" style="margin-top: 0.25rem;">Notes: <?= e((string)$batch['notes']) ?></div>
            <?php endif; ?>
          </div>

          <div style="text-align: right;">
            <span class="caption muted" style="display: block; text-transform: uppercase; font-weight: 600;">Remittable Subtotal</span>
            <strong style="font-size: 1.25rem; color: var(--brand, #0d6e57);" class="tabular">
              ₱<?= number_format((float)$batch['expected_total'], 2) ?>
            </strong>
          </div>
        </div>

        <div class="table-wrap">
          <table>
            <thead>
              <tr>
                <th>Order</th>
                <th>Customer</th>
                <th style="text-align: right;">Subtotal</th>
                <th>Receptionist</th>
                <th>Receipt Status</th>
                <th style="text-align: right;">Action</th>
              </tr>
            </thead>
            <tbody>
              <?php foreach ($allocations as $alloc): ?>
                <?php
                $allocId = (int)$alloc['allocation_id'];
                $ordId = (int)$alloc['order_id'];
                $recMeta = $receptionistReceiptMeta($alloc);
                $mgrMeta = $managerReceiptMeta($alloc);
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
                $isSelfReceiptBlocked = $isManagerOperator && (
                    ($empId > 0 && in_array($empId, $sourceEmpIds, true))
                    || ($actorUserId > 0 && in_array($actorUserId, $sourceUserIds, true))
                );
                ?>
                <tr id="bm-allocation-row-<?= $allocId ?>">
                  <td style="font-family: var(--font-mono, monospace); font-weight: 600;">
                    #ORD-<?= $ordId ?>
                    <div class="caption muted" style="font-weight: 400;"><?= e($ordDateLabel) ?></div>
                  </td>
                  <td>
                    <div style="font-weight: 500;"><?= e((string)$alloc['customer_name']) ?></div>
                  </td>
                  <td style="text-align: right;" class="tabular">
                    <strong>₱<?= number_format($allocAmt, 2) ?></strong>
                    <?php if ($delivFee > 0): ?>
                      <div class="caption muted">Excl. ₱<?= number_format($delivFee, 2) ?> fee</div>
                    <?php endif; ?>
                  </td>
                  <td>
                    <span class="status <?= e($recMeta['badge']) ?>"><?= e($recMeta['label']) ?></span>
                  </td>
                  <td>
                    <span class="status <?= e($mgrMeta['badge']) ?>"><?= e($mgrMeta['label']) ?></span>
                  </td>
                  <td style="text-align: right;">
                    <?php if ($mgrMeta['state'] === 'legacy_closed'): ?>
                      <span class="caption muted">Read-only</span>
                    <?php elseif ($mgrMeta['state'] === 'received'): ?>
                      <span class="caption muted">&mdash;</span>
                    <?php elseif (!$isManagerOperator): ?>
                      <span class="caption muted">Read-only</span>
                    <?php elseif ($isSelfReceiptBlocked): ?>
                      <span class="caption muted" title="You cannot acknowledge receipt for your own submitted remittance">Self-receipt blocked</span>
                    <?php else: ?>
                      <form method="post" action="<?= e($postActionPrefix) ?>/allocations/<?= $allocId ?>/receive" style="margin: 0; display: inline-block;">
                        <?= \App\Core\CSRF::field() ?>
                        <button type="submit" class="btn primary btn-sm">Received</button>
                      </form>
                    <?php endif; ?>
                  </td>
                </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>
      </section>
    <?php endforeach; ?>
  </div>
<?php endif; ?>
