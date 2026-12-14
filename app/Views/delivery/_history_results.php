<?php
$activeTab = $activeTab ?? 'deliveries';
$q = $searchQuery ?? '';
$deliveryRows = is_array($deliveryRows ?? null) ? $deliveryRows : [];
$remittanceRows = is_array($remittanceRows ?? null) ? $remittanceRows : [];

$perPage = 10;
$requestedPage = \App\Core\Pagination::parsePage($_GET['page'] ?? 1);
$paginationBasePath = '/delivery/history';
$paginationQuery = ['tab' => $activeTab];
if ($q !== '') {
    $paginationQuery['q'] = $q;
}

$formatPhDateTime = static function (?string $dt): string {
    if ($dt === null || trim($dt) === '') {
        return '—';
    }
    try {
        $d = new \DateTimeImmutable($dt, new \DateTimeZone('UTC'));
        return $d->setTimezone(new \DateTimeZone('Asia/Manila'))->format('M j, Y · g:i A');
    } catch (\Throwable $e) {
        return (string)$dt;
    }
};

$unitBadgeClass = static function (int $unitId): string {
    return match ($unitId) {
        1 => 'info',
        2 => 'ok',
        3 => 'warn',
        default => 'neutral',
    };
};
?>

<?php if ($activeTab === 'deliveries'): ?>
  <?php
  $totalItems = count($deliveryRows);
  $pagination = \App\Core\Pagination::resolve($totalItems, $requestedPage, $perPage);
  $pageRows = array_slice($deliveryRows, (int)$pagination['offset'], (int)$pagination['per_page']);
  $paginationAriaLabel = 'Delivery history pagination';
  ?>
  <?php if (empty($pageRows)): ?>
    <div class="empty">No completed or failed deliveries found<?= $q !== '' ? ' matching your search' : '' ?>.</div>
  <?php else: ?>
    <div class="table-wrap">
      <table>
        <thead>
          <tr>
            <th>Order ID</th>
            <th>Business Unit</th>
            <th>Customer / Barangay</th>
            <th>Completed / Failed Date</th>
            <th class="num">Delivery Fee</th>
            <th class="num">COD Amount</th>
            <th>Final Status</th>
          </tr>
        </thead>
        <tbody>
          <?php foreach ($pageRows as $row):
            $st = strtolower(trim((string)($row['order_status'] ?? '')));
            $isDelivered = ($st === 'completed');
            $statusLabel = match ($st) {
                'completed' => 'Delivered',
                'delivery_failed' => 'Delivery Failed',
                'void' => 'Void (Failed)',
                default => ucwords(str_replace('_', ' ', $st)),
            };
            $statusClass = $isDelivered ? 'ok' : 'err';
            $isCod = in_array(strtolower(trim((string)($row['payment_method'] ?? ''))), ['cod', 'cash'], true);
            $codAmt = $isCod ? (float)($row['remittable_amount'] ?? 0) : 0.0;
            $feeAmt = (float)($row['delivery_fee'] ?? 0);
            $brgy = trim((string)($row['delivery_barangay'] ?? ''));
            $city = trim((string)($row['delivery_city'] ?? ''));
            $loc = implode(', ', array_filter([$brgy, $city], static fn($v) => $v !== ''));
            $eventTs = $isDelivered
                ? (string)($row['order_completed_at'] ?? $row['updated_at'] ?? $row['order_date'] ?? '')
                : (string)($row['last_attempt_at'] ?? $row['updated_at'] ?? $row['order_date'] ?? '');
            $uId = (int)($row['business_unit_id'] ?? 1);
          ?>
            <tr>
              <td><strong class="tabular">#ORD-<?= (int)$row['order_id'] ?></strong></td>
              <td><span class="status <?= $unitBadgeClass($uId) ?>"><?= e((string)($row['unit_badge_label'] ?? 'Pet Store')) ?></span></td>
              <td>
                <div style="font-weight: 600;"><?= e((string)($row['customer_name'] ?? 'Customer')) ?></div>
                <?php if ($loc !== ''): ?>
                  <div class="caption muted"><?= e($loc) ?></div>
                <?php endif; ?>
              </td>
              <td class="tabular caption"><?= e($formatPhDateTime($eventTs)) ?></td>
              <td class="num tabular">
                <?php if ($isDelivered): ?>
                  <strong style="color: #15803d;">₱<?= number_format($feeAmt, 2) ?></strong>
                <?php else: ?>
                  <span class="muted">—</span>
                <?php endif; ?>
              </td>
              <td class="num tabular">
                <?php if ($isCod): ?>
                  ₱<?= number_format($codAmt, 2) ?>
                <?php else: ?>
                  <span class="caption muted">Online</span>
                <?php endif; ?>
              </td>
              <td><span class="status <?= $statusClass ?>"><?= e($statusLabel) ?></span></td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
    <?php require APP_ROOT . '/app/Views/partials/pagination.php'; ?>
  <?php endif; ?>

<?php else: /* Remittance History Tab */ ?>
  <?php
  $totalItems = count($remittanceRows);
  $pagination = \App\Core\Pagination::resolve($totalItems, $requestedPage, $perPage);
  $pageRows = array_slice($remittanceRows, (int)$pagination['offset'], (int)$pagination['per_page']);
  $paginationAriaLabel = 'Remittance history pagination';
  ?>
  <?php if (empty($pageRows)): ?>
    <div class="empty">No COD cash handover records found<?= $q !== '' ? ' matching your search' : '' ?>.</div>
  <?php else: ?>
    <div class="table-wrap">
      <table>
        <thead>
          <tr>
            <th>Order ID</th>
            <th>Business Unit</th>
            <th class="num">COD Amount</th>
            <th>Handover Status</th>
            <th>Confirmed By (Receptionist)</th>
            <th>Confirmation Timestamp</th>
          </tr>
        </thead>
        <tbody>
          <?php foreach ($pageRows as $row):
            $meta = is_array($row['dp_remit_meta'] ?? null) ? $row['dp_remit_meta'] : ['label' => 'Pending Remittance', 'badge' => 'warn'];
            $recName = trim((string)($row['receptionist_name'] ?? ''));
            $recAt = (string)($row['receptionist_confirmed_at'] ?? '');
            $uId = (int)($row['business_unit_id'] ?? 1);
          ?>
            <tr>
              <td><strong class="tabular">#ORD-<?= (int)$row['order_id'] ?></strong></td>
              <td><span class="status <?= $unitBadgeClass($uId) ?>"><?= e((string)($row['unit_badge_label'] ?? 'Pet Store')) ?></span></td>
              <td class="num tabular"><strong>₱<?= number_format((float)($row['remittable_amount'] ?? 0), 2) ?></strong></td>
              <td><span class="status <?= e((string)($meta['badge'] ?? 'warn')) ?>"><?= e((string)($meta['label'] ?? 'Pending Remittance')) ?></span></td>
              <td>
                <?php if ($recName !== ''): ?>
                  <?= e($recName) ?>
                <?php else: ?>
                  <span class="caption muted">Awaiting Receptionist</span>
                <?php endif; ?>
              </td>
              <td class="tabular caption">
                <?php if ($recAt !== ''): ?>
                  <?= e($formatPhDateTime($recAt)) ?>
                <?php else: ?>
                  <span class="muted">Collected <?= e($formatPhDateTime((string)($row['cod_collected_at'] ?? ''))) ?></span>
                <?php endif; ?>
              </td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
    <?php require APP_ROOT . '/app/Views/partials/pagination.php'; ?>
  <?php endif; ?>
<?php endif; ?>
