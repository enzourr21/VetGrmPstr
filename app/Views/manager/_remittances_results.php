<?php
$q = $searchQuery ?? '';
$remitTab = $remitTab ?? 'all';
$tabLabels = $tabLabels ?? [
    'all' => 'All',
    'received' => 'Received',
    'not_received' => 'Not Received',
];
$isManagerOperator = !empty($isManagerOperator);
$empId = (int)($empId ?? 0);
$actorUserId = (int)($actorUserId ?? 0);
$postActionPrefix = (!empty($isSuper) && !empty($_SERVER['REQUEST_URI']) && str_contains((string)$_SERVER['REQUEST_URI'], '/manager/units/'))
    ? '/manager/units/' . (int)$unitId . '/remittances'
    : '/manager/remittances';

$dpReceiptMeta = static function (array $alloc): array {
    if (!empty($alloc['is_historically_closed'])) {
        return ['label' => 'Closed (Legacy)', 'badge' => 'neutral'];
    }
    return ['label' => 'Received', 'badge' => 'ok'];
};

$receptionistReceiptMeta = static function (array $alloc): array {
    if (!empty($alloc['is_historically_closed'])) {
        return ['label' => 'Closed (Legacy)', 'badge' => 'neutral'];
    }
    if (!empty($alloc['is_online_order']) || !empty($alloc['receptionist_received'])) {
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

$rows = $remittanceRows ?? null;
if ($rows === null) {
    $rows = [];
    foreach (($remittanceBatches ?? []) as $batch) {
        foreach (($batch['allocations'] ?? []) as $alloc) {
            $rows[] = [
                'row_type' => 'cod_allocation',
                'alloc' => $alloc,
                'courier_name' => (string)($batch['courier_name'] ?? ''),
                'courier_employee_id' => (int)($batch['courier_employee_id'] ?? 0),
                'courier_user_account_id' => (int)($batch['courier_user_account_id'] ?? 0),
                'submitted_at' => (string)($batch['submitted_at'] ?? ''),
            ];
        }
    }
}
?>
<?php if (empty($rows)): ?>
  <div class="dlv-empty">
    <p class="muted" style="margin: 0;">
      No remittances found in <strong><?= e($tabLabels[$remitTab] ?? 'this view') ?></strong><?= $q !== '' ? ' matching "' . e($q) . '"' : '' ?>.
    </p>
  </div>
<?php else: ?>
  <div class="table-wrap dlv-table-wrap">
    <table class="dlv-table">
      <thead>
        <tr>
          <th>Order</th>
          <th>Customer</th>
          <th>Courier</th>
          <th class="right">Subtotal</th>
          <th>Delivery Personnel</th>
          <th>Receptionist</th>
          <th>Business Manager</th>
          <th class="right">Action</th>
        </tr>
      </thead>
      <tbody>
        <?php foreach ($rows as $row):
          $alloc = $row['alloc'];
          $isOnlineOrder = !empty($alloc['is_online_order']) || (($row['row_type'] ?? '') === 'online_order');
          $allocId = (int)($alloc['allocation_id'] ?? 0);
          $ordId = (int)$alloc['order_id'];
          $rowDomId = $isOnlineOrder ? ('bm-online-order-row-' . $ordId) : ('bm-allocation-row-' . $allocId);
          $modalDomId = $isOnlineOrder ? ('remit-order-modal-order-' . $ordId) : ('remit-order-modal-' . $allocId);
          $courierEmpId = (int)($row['courier_employee_id'] ?? 0);
          $courierUserId = (int)($row['courier_user_account_id'] ?? 0);
          $dpMeta = $dpReceiptMeta($alloc);
          $recMeta = $receptionistReceiptMeta($alloc);
          $mgrMeta = $managerReceiptMeta($alloc);
          $allocAmt = (float)$alloc['allocated_amount'];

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
          $isSelfReceiptBlocked = !$isOnlineOrder && $isManagerOperator && (
              ($empId > 0 && in_array($empId, $sourceEmpIds, true))
              || ($actorUserId > 0 && in_array($actorUserId, $sourceUserIds, true))
          );
          $receiveAction = $isOnlineOrder
              ? ($postActionPrefix . '/orders/' . $ordId . '/receive')
              : ($postActionPrefix . '/allocations/' . $allocId . '/receive');
        ?>
          <tr id="<?= e($rowDomId) ?>"
              class="clickable-row order-table-row"
              data-modal-open="<?= e($modalDomId) ?>"
              tabindex="0"
              aria-label="Open details for Order #ORD-<?= $ordId ?>">
            <td class="tabular dlv-order-id">
              <div class="dlv-cell-primary">#ORD-<?= $ordId ?></div>
            </td>
            <td>
              <div class="dlv-cell-primary"><?= e((string)$alloc['customer_name']) ?></div>
            </td>
            <td>
              <div class="dlv-cell-primary"><?= e($row['courier_name']) ?></div>
            </td>
            <td class="right tabular">
              <div class="rmt-alloc-amt price">₱<?= number_format($allocAmt, 2) ?></div>
            </td>
            <td>
              <div class="dlv-status-cell">
                <span class="status <?= e($dpMeta['badge']) ?>"><?= e($dpMeta['label']) ?></span>
              </div>
            </td>
            <td>
              <div class="dlv-status-cell">
                <span class="status <?= e($recMeta['badge']) ?>"><?= e($recMeta['label']) ?></span>
              </div>
            </td>
            <td>
              <div class="dlv-status-cell">
                <span class="status <?= e($mgrMeta['badge']) ?>"><?= e($mgrMeta['label']) ?></span>
              </div>
            </td>
            <td class="right">
              <?php if ($mgrMeta['state'] === 'legacy_closed'): ?>
                <span class="caption muted">Read-only</span>
              <?php elseif ($mgrMeta['state'] === 'received'): ?>
                <span class="caption muted">&mdash;</span>
              <?php elseif (!$isManagerOperator): ?>
                <span class="caption muted">Read-only</span>
              <?php elseif ($isSelfReceiptBlocked): ?>
                <span class="caption muted" title="You cannot acknowledge receipt for your own submitted remittance">Self-receipt blocked</span>
              <?php else: ?>
                <form method="post" action="<?= e($receiveAction) ?>" style="margin: 0; display: inline-block;">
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

  <?php foreach ($rows as $row):
    $modalAlloc = $row['alloc'];
    $modalIsOnlineOrder = !empty($modalAlloc['is_online_order']) || (($row['row_type'] ?? '') === 'online_order');
    $modalId = $modalIsOnlineOrder
        ? ('remit-order-modal-order-' . (int)$modalAlloc['order_id'])
        : ('remit-order-modal-' . (int)($modalAlloc['allocation_id'] ?? 0));
    $modalCourierName = $row['courier_name'];
    $modalSubmittedAt = $row['submitted_at'];
    $modalViewerRole = 'manager';
    require dirname(__DIR__) . '/partials/_remittance_order_modal.php';
  endforeach; ?>
<?php endif; ?>
