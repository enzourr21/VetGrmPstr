<?php
$q = $searchQuery ?? '';
$remitTab = $remitTab ?? 'all';
$tabLabels = $tabLabels ?? [
    'all' => 'All',
    'received' => 'Received',
    'not_received' => 'Not Received',
];
$rows = $remittanceRows ?? null;
if ($rows === null) {
    $rows = [];
    foreach (($remittanceBatches ?? []) as $batch) {
        foreach (($batch['allocations'] ?? []) as $alloc) {
            $rows[] = [
                'row_type' => 'cod_allocation',
                'alloc' => $alloc,
                'courier_name' => (string)($batch['courier_name'] ?? ''),
                'submitted_at' => (string)($batch['submitted_at'] ?? ''),
            ];
        }
    }
}
?>
<?php if (empty($rows)): ?>
  <div class="dlv-empty">
    <p class="muted" style="margin: 0;">
      No remittance records found in <strong><?= e($tabLabels[$remitTab] ?? 'this view') ?></strong><?= $q !== '' ? ' matching "' . e($q) . '"' : '' ?>.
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
          <th>Receptionist</th>
        </tr>
      </thead>
      <tbody>
        <?php foreach ($rows as $row):
          $alloc = $row['alloc'];
          $isOnlineOrder = !empty($alloc['is_online_order']) || (($row['row_type'] ?? '') === 'online_order');
          $allocId = (int)($alloc['allocation_id'] ?? 0);
          $ordId = (int)$alloc['order_id'];
          $rowDomId = $isOnlineOrder ? ('online-order-row-' . $ordId) : ('allocation-row-' . $allocId);
          $modalDomId = $isOnlineOrder ? ('remit-order-modal-order-' . $ordId) : ('remit-order-modal-' . $allocId);
          $allocAmt = (float)$alloc['allocated_amount'];
          $isHistClosed = !empty($alloc['is_historically_closed']);
          $recReceived = $isOnlineOrder || !empty($alloc['receptionist_received']);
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
                <?php if ($isHistClosed): ?>
                  <span class="status neutral">Closed (Legacy)</span>
                <?php else: ?>
                  <span class="status <?= $recReceived ? 'ok' : 'warn' ?>"><?= $recReceived ? 'Received' : 'Not received' ?></span>
                <?php endif; ?>
              </div>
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
    $modalViewerRole = 'delivery';
    require dirname(__DIR__) . '/partials/_remittance_order_modal.php';
  endforeach; ?>
<?php endif; ?>
