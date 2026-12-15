<?php
$activeTab = (($activeTab ?? 'clinic') === 'grooming') ? 'grooming' : 'clinic';
$clinicRows = $clinicRows ?? [];
$groomingRows = $groomingRows ?? [];
$clinicTotal = (int)($clinicTotal ?? count($clinicRows));
$groomingTotal = (int)($groomingTotal ?? count($groomingRows));
$activeRows = $activeTab === 'grooming' ? $groomingRows : $clinicRows;
$activePagination = $activeTab === 'grooming' ? ($groomingPagination ?? null) : ($clinicPagination ?? null);
$newHref = $activeTab === 'grooming' ? '/appointments/new?type=grooming' : '/appointments/new?type=medical';
?>
<div class="orders-tab-bar" role="tablist" aria-label="Appointment service units">
  <a
    href="/appointments?tab=clinic"
    class="orders-tab <?= $activeTab === 'clinic' ? 'is-active' : '' ?>"
    role="tab"
    aria-selected="<?= $activeTab === 'clinic' ? 'true' : 'false' ?>"
    style="text-decoration: none;"
    data-async-link
  >
    <span>Veterinary Clinic</span>
    <span class="orders-tab-count tabular"><?= $clinicTotal ?></span>
  </a>
  <a
    href="/appointments?tab=grooming"
    class="orders-tab <?= $activeTab === 'grooming' ? 'is-active' : '' ?>"
    role="tab"
    aria-selected="<?= $activeTab === 'grooming' ? 'true' : 'false' ?>"
    style="text-decoration: none;"
    data-async-link
  >
    <span>Grooming Services</span>
    <span class="orders-tab-count tabular"><?= $groomingTotal ?></span>
  </a>
</div>

<?php if (!$activeRows): ?>
  <div class="card">
    <h3>No <?= $activeTab === 'grooming' ? 'grooming' : 'veterinary clinic' ?> appointments yet</h3>
    <p class="muted" style="margin-bottom: 1rem;">
      <?= $activeTab === 'grooming'
        ? 'Select your registered pets and grooming services to submit a grooming appointment request.'
        : 'Select your registered pets to submit a veterinary clinic appointment request.' ?>
    </p>
    <a class="btn" href="<?= e($newHref) ?>">Request an appointment</a>
  </div>
<?php else: ?>
<div class="table-wrap">
<table>
  <thead><tr><th>#</th><th>Service Unit</th><th>Pets</th><th>Preferred</th><th>Submitted</th><th>Status</th></tr></thead>
  <tbody>
  <?php foreach ($activeRows as $r):
    $apptId = (int)$r['appointment_id'];
    $apptHref = '/appointments/' . $apptId;
    $rawSt = (string)($r['status_name'] ?? 'Pending');
    $isProcessing = ($rawSt === 'Pending' && empty($r['appointment_begin']));
    $displaySt = match (true) {
        $isProcessing => 'Processing',
        $rawSt === 'Awaiting Customer Response' => 'Awaiting Confirmation',
        default => $rawSt,
    };
    $stCls = match ($rawSt) {
        'Confirmed', 'In Progress', 'Completed' => 'ok',
        'Checked-In' => 'info',
        'Rejected', 'Cancelled', 'No-Show', 'Expired' => 'err',
        default => 'warn',
    };
    $prefDisplay = !empty($r['proposed_start_at']) && $rawSt === 'Awaiting Customer Response'
        ? date('Y-m-d g:i A', strtotime((string)$r['proposed_start_at']))
        : trim((string)$r['preferred_date'] . ' ' . ($r['preferred_time'] ? date('g:i A', strtotime((string)$r['preferred_time'])) : 'Anytime'));
  ?>
    <tr class="clickable-row" data-detail-modal-url="<?= e($apptHref . '?modal=1') ?>" data-detail-modal-fallback="<?= e($apptHref) ?>" data-detail-modal-title="Appointment request #<?= $apptId ?>" tabindex="0">
      <td class="tabular"><a href="<?= e($apptHref) ?>" data-detail-modal-trigger>#<?= $apptId ?></a></td>
      <td><span class="meta-label"><?= e($r['business_unit_name'] ?? (($r['appointment_type'] ?? '') === 'medical' ? 'Veterinary Clinic' : 'Grooming Services')) ?></span></td>
      <td><strong><?= e($r['pets']) ?></strong></td>
      <td class="tabular"><?= e($prefDisplay) ?></td>
      <td class="tabular caption"><?= e($r['created_at']) ?></td>
      <td><span class="status <?= e($stCls) ?>"><?= e($displaySt) ?></span></td>
    </tr>
  <?php endforeach; ?>
  </tbody>
</table>
</div>
<?php
  $pagination = $activePagination;
  $paginationBasePath = '/appointments';
  $paginationQuery = ['tab' => $activeTab];
  $paginationAriaLabel = 'My Appointments pagination';
  $paginationAlwaysShow = true;
  require APP_ROOT . '/app/Views/partials/pagination.php';
?>
<?php endif; ?>
