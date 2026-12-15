<?php
/**
 * Shared Grooming appointment detail sections (Appointment Details + vertical per-pet service cards).
 * Used by both the top-layer Appointment Modal (?modal=1) and the standalone fallback view (staff/appointment.php).
 */
$apptId = (int)$a['appointment_id'];
$statusName = (string)$a['status_name'];
$isWorkerView = !empty($isSalonWorker);
$nextWorkerStatus = $allowedNextStatus ?? null;
$showCancelBtn = !empty($canCancel) && \App\Services\GroomingWorkflowService::isCancellableStatus($statusName);
$isModalRender = !empty($isModalPartial);
$returnTo = trim((string)($returnToPath ?? ''));
if (!in_array($returnTo, ['/staff/appointments', '/staff/overview'], true)) {
    $returnTo = '';
}
$statusClass = match ($statusName) {
    'Confirmed', 'Completed', 'In Progress' => 'ok',
    'Pending', 'Awaiting Customer Response' => 'warn',
    'Cancelled', 'Rejected' => 'err',
    default => '',
};

$cleanNote = static function (?string $raw): string {
    $txt = trim((string)$raw);
    return (string)preg_replace('/^\s*\[SAMPLE\]\s*/i', '', $txt);
};

$formatDobAge = static function (?string $dob): string {
    $raw = trim((string)$dob);
    if ($raw === '') return 'Not recorded';
    $dt = \DateTimeImmutable::createFromFormat('Y-m-d', $raw);
    if (!$dt) return $raw;
    $now = new \DateTimeImmutable('today');
    $diff = $dt->diff($now);
    $age = $diff->y > 0
        ? ($diff->y . ' yr' . ($diff->y === 1 ? '' : 's'))
        : ($diff->m > 0 ? ($diff->m . ' mo' . ($diff->m === 1 ? '' : 's')) : 'Under 1 mo');
    return $dt->format('M j, Y') . ' (' . $age . ')';
};

// Group services under each pet card (match by pet_id, fallback to pet_name)
$petCards = [];
$petIndexById = [];
$petIndexByName = [];

foreach (($pets ?? []) as $p) {
    $pid = (int)($p['pet_id'] ?? 0);
    $pname = trim((string)($p['pet_name'] ?? ''));
    $cardIdx = count($petCards);
    $petCards[$cardIdx] = [
        'pet_id' => $pid,
        'pet_name' => $pname !== '' ? $pname : 'Pet',
        'species' => trim((string)($p['species'] ?? '')),
        'breed' => trim((string)($p['breed'] ?? '')),
        'sex' => trim((string)($p['sex'] ?? '')),
        'date_of_birth' => trim((string)($p['date_of_birth'] ?? '')),
        'weight_kg' => $p['weight_kg'] ?? null,
        'color_markings' => trim((string)($p['color_markings'] ?? '')),
        'image_url' => trim((string)($p['image_url'] ?? '')),
        'notes' => $cleanNote($p['notes'] ?? ''),
        'services' => [],
    ];
    if ($pid > 0) $petIndexById[$pid] = $cardIdx;
    if ($pname !== '') $petIndexByName[strtolower($pname)] = $cardIdx;
}

foreach (($lines ?? []) as $l) {
    $lpid = (int)($l['pet_id'] ?? 0);
    $lpname = trim((string)($l['pet_name'] ?? ''));
    $targetIdx = null;
    if ($lpid > 0 && isset($petIndexById[$lpid])) {
        $targetIdx = $petIndexById[$lpid];
    } elseif ($lpname !== '' && isset($petIndexByName[strtolower($lpname)])) {
        $targetIdx = $petIndexByName[strtolower($lpname)];
    } else {
        $targetIdx = count($petCards);
        $petCards[$targetIdx] = [
            'pet_id' => $lpid,
            'pet_name' => $lpname !== '' ? $lpname : 'Pet',
            'species' => trim((string)($l['species'] ?? '')),
            'breed' => trim((string)($l['breed'] ?? '')),
            'sex' => trim((string)($l['sex'] ?? '')),
            'date_of_birth' => '',
            'weight_kg' => $l['weight_kg'] ?? null,
            'color_markings' => '',
            'image_url' => '',
            'notes' => $cleanNote($l['notes'] ?? ''),
            'services' => [],
        ];
        if ($lpid > 0) $petIndexById[$lpid] = $targetIdx;
        if ($lpname !== '') $petIndexByName[strtolower($lpname)] = $targetIdx;
    }

    $petCards[$targetIdx]['services'][] = [
        'service_name' => (string)($l['service_name'] ?? ''),
        'duration' => (int)($l['estimated_duration_minutes'] ?? 0),
        'price' => (float)($l['requested_price'] ?? ($l['price'] ?? 0)),
    ];
}

$petCardCount = count($petCards);
$scheduledDate = trim((string)($a['preferred_date'] ?? ''));
$scheduledTimeRaw = trim((string)($a['preferred_time'] ?? ''));
$scheduledDisplay = $scheduledDate;
if ($scheduledDate !== '') {
    $dObj = \DateTimeImmutable::createFromFormat('Y-m-d', $scheduledDate);
    if ($dObj) $scheduledDisplay = $dObj->format('M j, Y');
}
if ($scheduledTimeRaw !== '') {
    $tObj = \DateTimeImmutable::createFromFormat('H:i:s', strlen($scheduledTimeRaw) === 5 ? $scheduledTimeRaw . ':00' : $scheduledTimeRaw);
    $scheduledDisplay .= ' · ' . ($tObj ? $tObj->format('g:i A') : substr($scheduledTimeRaw, 0, 5));
} else {
    $scheduledDisplay .= ' · Any time';
}

$nonCancelNext = !$isWorkerView
    ? array_values(array_filter($next ?? [], static fn(string $n): bool => $n !== 'Cancelled' && $n !== 'No-Show'))
    : [];
$hasFooterActions = $isWorkerView
    ? ($nextWorkerStatus === 'In Progress' || $nextWorkerStatus === 'Completed' || $showCancelBtn)
    : (!empty($nonCancelNext) || $showCancelBtn);
?>
<?php if ($isModalRender): ?>
<div class="staff-appt-modal-head">
  <div class="staff-appt-modal-title-group">
    <h2 id="staff-appointment-modal-title">Appointment #<?= $apptId ?></h2>
    <span class="status <?= e($statusClass) ?>"><?= e($statusName) ?></span>
  </div>
  <button type="button" class="staff-appt-modal-close" onclick="closeStaffAppointmentModal()" aria-label="Close">&times;</button>
</div>
<div class="staff-appt-modal-body">
<?php endif; ?>

  <!-- Unified Appointment Details (Customer name, Contact, Schedule, Notes) -->
  <section class="appt-details-section<?= $isModalRender ? ' is-flat' : ' appt-details-card' ?>" aria-labelledby="appt-details-heading-<?= $apptId ?>">
    <?php if (!$isModalRender): ?>
      <div class="appt-details-card-head">
        <h2 id="appt-details-heading-<?= $apptId ?>">Appointment Details</h2>
      </div>
    <?php else: ?>
      <h3 class="appt-modal-section-label" id="appt-details-heading-<?= $apptId ?>">Appointment Details</h3>
    <?php endif; ?>

    <div class="appt-details-grid">
      <div class="appt-meta-item">
        <span class="appt-meta-label">Customer</span>
        <span class="appt-meta-value"><?= e(trim((string)$a['first_name'] . ' ' . (string)$a['last_name'])) ?></span>
      </div>
      <div class="appt-meta-item">
        <span class="appt-meta-label">Contact</span>
        <span class="appt-meta-sub"><?= e((string)($a['email'] ?? 'No email on file')) ?></span>
        <span class="appt-meta-sub tabular"><?= e(!empty($a['phone']) ? (string)$a['phone'] : 'No phone on file') ?></span>
      </div>
      <div class="appt-meta-item">
        <span class="appt-meta-label">Scheduled</span>
        <span class="appt-meta-value tabular"><?= e($scheduledDisplay) ?></span>
      </div>
      <div class="appt-meta-item">
        <span class="appt-meta-label">Requested at</span>
        <span class="appt-meta-value tabular"><?= e((string)$a['created_at']) ?></span>
      </div>
    </div>

    <?php
      $apptDisplayNotes = array_key_exists('display_notes', $a)
          ? (string)$a['display_notes']
          : (string)(\App\Services\GroomingWorkflowService::parseCustomerAppointmentNotes($a['notes'] ?? null)['display_notes'] ?? '');
    ?>
    <?php if (!empty($a['cancellation_reason']) || $apptDisplayNotes !== ''): ?>
      <div class="appt-details-extra">
        <?php if (!empty($a['cancellation_reason'])): ?>
          <p class="appt-details-cancel-note">
            <strong>Cancellation Reason:</strong> <?= e((string)$a['cancellation_reason']) ?>
            <?php if (!empty($a['cancelled_at'])): ?> (<?= e((string)$a['cancelled_at']) ?> UTC)<?php endif; ?>
          </p>
        <?php endif; ?>
        <?php if ($apptDisplayNotes !== ''): ?>
          <div class="appt-meta-item">
            <span class="appt-meta-label">Notes</span>
            <p class="appt-details-notes" style="overflow-wrap: anywhere;"><?= e($apptDisplayNotes) ?></p>
          </div>
        <?php endif; ?>
      </div>
    <?php endif; ?>
  </section>

  <!-- Pets & Requested Services: 1 vertical card per pet (3 per row when multiple pets) -->
  <section class="appt-pets-section" aria-labelledby="pet-services-heading-<?= $apptId ?>">
    <div class="appt-section-bar">
      <?php if ($isModalRender): ?>
        <h3 class="appt-modal-section-label" id="pet-services-heading-<?= $apptId ?>" style="margin: 0;">Grooming Services</h3>
      <?php else: ?>
        <h2 id="pet-services-heading-<?= $apptId ?>">Grooming Services</h2>
      <?php endif; ?>
      <span class="appt-section-hint">Click a pet card for full pet info</span>
    </div>

    <?php if ($petCardCount === 0): ?>
      <div class="appt-empty-services">No pets or services linked to this appointment.</div>
    <?php else: ?>
      <div class="appt-pet-grid<?= $petCardCount === 1 ? ' is-single' : '' ?>" data-pet-cards-grid>
        <?php foreach ($petCards as $pet):
          $petModalPayload = [
              'pet_name' => $pet['pet_name'],
              'species' => $pet['species'] !== '' ? $pet['species'] : 'Not specified',
              'breed' => $pet['breed'] !== '' ? $pet['breed'] : 'Not specified',
              'sex' => $pet['sex'] !== '' ? ucfirst($pet['sex']) : 'Not specified',
              'weight' => ($pet['weight_kg'] !== null && $pet['weight_kg'] !== '') ? ($pet['weight_kg'] . ' kg') : 'Not recorded',
              'dob' => $formatDobAge($pet['date_of_birth']),
              'color_markings' => $pet['color_markings'] !== '' ? $pet['color_markings'] : 'Not recorded',
              'image_url' => $pet['image_url'],
              'notes' => $pet['notes'] !== '' ? $pet['notes'] : 'No special pet notes on file.',
              'services' => array_map(static function (array $sv) use ($isWorkerView): array {
                  return [
                      'service_name' => $sv['service_name'],
                      'duration' => $sv['duration'] . ' min',
                      'price' => $isWorkerView ? '' : money($sv['price']),
                  ];
              }, $pet['services']),
          ];
          $breedLine = $pet['breed'] !== '' ? $pet['breed'] : ($pet['species'] !== '' ? $pet['species'] : 'Breed not set');
        ?>
          <article
            class="appt-pet-svc-card"
            role="button"
            tabindex="0"
            data-pet-info-card
            data-pet-info='<?= e(json_encode($petModalPayload, JSON_UNESCAPED_SLASHES)) ?>'
            aria-label="View pet information for <?= e($pet['pet_name']) ?>"
          >
            <div class="appt-pet-media">
              <?php if ($pet['image_url'] !== ''): ?>
                <img src="<?= e($pet['image_url']) ?>" alt="<?= e($pet['pet_name']) ?>" loading="lazy">
              <?php else: ?>
                <span class="appt-pet-media-placeholder" aria-hidden="true">
                  <svg width="42" height="42" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.55" stroke-linecap="round" stroke-linejoin="round">
                    <circle cx="11" cy="4" r="2"></circle>
                    <circle cx="18" cy="8" r="2"></circle>
                    <circle cx="20" cy="16" r="2"></circle>
                    <path d="M9 10a5 5 0 0 1 5 5v3.5a3.5 3.5 0 0 1-6.84 1.045Q6.52 17.48 4.46 16.84A3.5 3.5 0 0 1 5.5 10Z"></path>
                  </svg>
                </span>
              <?php endif; ?>
              <?php if ($pet['species'] !== ''): ?>
                <span class="appt-pet-species-tag"><?= e($pet['species']) ?></span>
              <?php endif; ?>
            </div>

            <div class="appt-pet-body">
              <h3 class="appt-pet-title"><?= e($pet['pet_name']) ?></h3>
              <p class="appt-pet-breed"><?= e($breedLine) ?></p>

              <div class="appt-pet-services-block">
                <span class="appt-pet-services-label">Requested Services</span>
                <?php if (empty($pet['services'])): ?>
                  <span class="muted" style="font-size: 0.83rem;">No services listed</span>
                <?php else: ?>
                  <?php foreach ($pet['services'] as $sv): ?>
                    <div class="appt-pet-svc-item">
                      <span class="appt-pet-svc-item-name"><?= e($sv['service_name']) ?></span>
                      <span class="appt-pet-svc-item-meta">
                        <span><?= (int)$sv['duration'] ?> min</span>
                        <?php if (!$isWorkerView): ?>
                          <span class="appt-pet-svc-item-price"><?= money($sv['price']) ?></span>
                        <?php endif; ?>
                      </span>
                    </div>
                  <?php endforeach; ?>
                <?php endif; ?>
              </div>

              <div class="appt-pet-card-foot">
                <span>Pet information</span>
                <span aria-hidden="true">&rarr;</span>
              </div>
            </div>
          </article>
        <?php endforeach; ?>
      </div>
    <?php endif; ?>
  </section>

<?php if ($isModalRender): ?>
</div>
<?php if ($hasFooterActions): ?>
<div class="staff-appt-modal-foot" data-salon-worker-actions>
  <?php if ($isWorkerView): ?>
    <?php if ($showCancelBtn): ?>
      <button
        type="button"
        class="btn ghost btn-sm"
        style="color: var(--err); border-color: var(--err);"
        id="open-cancel-dialog-btn"
        onclick="openGroomingCancelDialog(<?= $apptId ?>, '/staff/appointments/<?= $apptId ?>/cancel')"
      >Cancel</button>
    <?php endif; ?>
    <?php if ($nextWorkerStatus === 'In Progress'): ?>
      <form method="post" action="/staff/appointments/<?= $apptId ?>/start" style="margin: 0;">
        <?= \App\Core\CSRF::field() ?>
        <?php if ($returnTo !== ''): ?><input type="hidden" name="return_to" value="<?= e($returnTo) ?>"><?php endif; ?>
        <button class="btn primary btn-sm" type="submit">Start Appointment</button>
      </form>
    <?php elseif ($nextWorkerStatus === 'Completed'): ?>
      <form method="post" action="/staff/appointments/<?= $apptId ?>/complete" style="margin: 0;">
        <?= \App\Core\CSRF::field() ?>
        <?php if ($returnTo !== ''): ?><input type="hidden" name="return_to" value="<?= e($returnTo) ?>"><?php endif; ?>
        <button class="btn primary btn-sm" type="submit">Mark Completed</button>
      </form>
    <?php endif; ?>
  <?php else: ?>
    <?php if ($showCancelBtn): ?>
      <button
        type="button"
        class="btn ghost btn-sm"
        style="color: var(--err); border-color: var(--err);"
        id="open-cancel-dialog-btn"
        onclick="openGroomingCancelDialog(<?= $apptId ?>, '/staff/appointments/<?= $apptId ?>/cancel')"
      >Cancel</button>
    <?php endif; ?>
    <?php if ($nonCancelNext): ?>
      <form method="post" action="/staff/appointments/<?= $apptId ?>/status" class="row" style="margin: 0; gap: 0.45rem;">
        <?= \App\Core\CSRF::field() ?>
        <?php foreach ($nonCancelNext as $n): ?>
          <button class="btn btn-sm <?= $n === 'Rejected' ? 'danger' : '' ?>" type="submit" name="status" value="<?= e($n) ?>"><?= e($n) ?></button>
        <?php endforeach; ?>
      </form>
    <?php endif; ?>
  <?php endif; ?>
</div>
<?php endif; ?>
<?php endif; ?>
