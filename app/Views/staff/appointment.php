<a class="breadcrumb-link" href="/staff/appointments"><span class="arrow-back" aria-hidden="true">&larr;</span> Back to list</a>
<div class="page-header">
  <div>
    <h1>Request #<?= (int)$a['appointment_id'] ?></h1>
    <p class="muted tabular">Requested at: <?= e($a['created_at']) ?></p>
  </div>
  <span class="status <?= $a['status_name'] === 'Confirmed' ? 'ok' : ($a['status_name'] === 'Pending' ? 'warn' : 'err') ?>"><?= e($a['status_name']) ?></span>
</div>

<div class="grid-2" style="margin-bottom: 1.5rem;">
  <div class="card">
    <h2 style="margin-top:0">Customer</h2>
    <p><strong><?= e($a['first_name'] . ' ' . $a['last_name']) ?></strong><br><?= e($a['email']) ?><br><?= e($a['phone'] ?: 'No phone on file') ?></p>
  </div>
  <div class="card">
    <h2 style="margin-top:0">Request</h2>
    <p>
      Status: <span class="status <?= $a['status_name'] === 'Confirmed' ? 'ok' : ($a['status_name'] === 'Pending' ? 'warn' : 'err') ?>"><?= e($a['status_name']) ?></span><br>
      Requested at: <span class="tabular"><?= e($a['created_at']) ?></span><br>
      Preferred: <span class="tabular"><?= e($a['preferred_date']) ?> <?= e($a['preferred_time'] ? substr($a['preferred_time'], 0, 5) : '(no time given)') ?></span>
    </p>
    <?php if ($a['notes']): ?><p class="muted">Customer notes: <?= e($a['notes']) ?></p><?php endif; ?>
  </div>
</div>

<h2>Pets</h2>
<table>
  <thead><tr><th>Name</th><th>Species</th><th>Breed</th><th>Sex</th><th>Weight</th><th>Notes</th></tr></thead>
  <tbody>
  <?php foreach ($pets as $p): ?>
    <tr><td><strong><?= e($p['pet_name']) ?></strong></td><td><?= e($p['species']) ?></td><td><?= e($p['breed']) ?></td><td><?= e(ucfirst($p['sex'])) ?></td><td class="tabular"><?= $p['weight_kg'] ? e($p['weight_kg']) . ' kg' : '' ?></td><td><?= e($p['notes']) ?></td></tr>
  <?php endforeach; ?>
  </tbody>
</table>

<h2><?= !empty($isSalonWorker) ? 'Eligible grooming services' : 'Selected services' ?></h2>
<table>
  <thead>
    <tr>
      <th>Pet</th>
      <th>Service</th>
      <th>Duration</th>
      <?php if (!empty($isSalonWorker)): ?>
        <th>Status</th>
        <th>Progress</th>
      <?php else: ?>
        <th class="right">Price</th>
      <?php endif; ?>
    </tr>
  </thead>
  <tbody>
  <?php foreach ($lines as $l): ?>
    <tr>
      <td><strong><?= e($l['pet_name']) ?></strong></td>
      <td><?= e($l['service_name']) ?></td>
      <td class="tabular"><?= (int)$l['estimated_duration_minutes'] ?> min</td>
      <?php if (!empty($isSalonWorker)): ?>
        <?php
          $psStatus = (string)($l['performed_status'] ?? 'pending');
          $nextTarget = \App\Services\GroomingWorkflowService::allowedNextWorkerStatus($psStatus);
          $statusLabel = match ($psStatus) {
              'in_progress' => 'In Progress',
              'completed' => 'Completed',
              'cancelled' => 'Cancelled',
              default => 'Pending',
          };
          $statusClass = match ($psStatus) {
              'in_progress' => 'warn',
              'completed' => 'ok',
              'cancelled' => 'err',
              default => '',
          };
        ?>
        <td><span class="status <?= e($statusClass) ?>"><?= e($statusLabel) ?></span></td>
        <td>
          <?php if ($nextTarget !== null): ?>
            <form method="post" action="/staff/appointments/<?= (int)$a['appointment_id'] ?>/progress" class="row" style="gap: 0.4rem; align-items: center; flex-wrap: wrap; margin: 0;">
              <?= \App\Core\CSRF::field() ?>
              <input type="hidden" name="performed_service_id" value="<?= (int)($l['performed_service_id'] ?? 0) ?>">
              <input type="hidden" name="target_status" value="<?= e($nextTarget) ?>">
              <input type="text" name="notes" placeholder="Optional note" maxlength="500" style="width: 170px; font-size: 0.84rem; padding: 0.3rem 0.5rem;">
              <button class="btn <?= $nextTarget === 'completed' ? 'primary' : 'secondary' ?> btn-sm" type="submit">
                <?= $nextTarget === 'in_progress' ? 'Start Service' : 'Mark Completed' ?>
              </button>
            </form>
          <?php else: ?>
            <span class="caption muted">No further worker action</span>
          <?php endif; ?>
        </td>
      <?php else: ?>
        <td class="right price"><?= money($l['requested_price']) ?></td>
      <?php endif; ?>
    </tr>
  <?php endforeach; ?>
  </tbody>
</table>

<?php if (empty($isSalonWorker)): ?>
<?php
  $mon = is_array($progressMonitoring ?? null) ? $progressMonitoring : null;
  $monServices = $mon['services'] ?? [];
  $monHistory = $mon['progress_history'] ?? [];
  $monParticipants = $mon['participants'] ?? [];
  $canCorrectHere = !empty($canCorrectServices)
    && !in_array((string)($a['status_name'] ?? ''), \App\Services\GroomingWorkflowService::NON_CORRECTABLE_APPOINTMENT_STATUSES, true);
  $fmtStatus = static function (?string $st): array {
      return match ($st) {
          'in_progress' => ['In Progress', 'warn'],
          'completed' => ['Completed', 'ok'],
          'cancelled' => ['Cancelled', 'err'],
          'pending' => ['Pending', ''],
          default => [ucfirst((string)$st), ''],
      };
  };
?>
<?php if ($mon !== null): ?>
<div class="card" style="margin-top: 1.5rem;" data-staff-progress-monitor="<?= $canCorrectHere ? 'receptionist' : 'readonly' ?>">
  <h2 style="margin-top: 0;">Service Progress &amp; Salon Worker Participation</h2>
  <p class="caption muted" style="margin-top: -0.35rem; margin-bottom: 1rem;">
    <strong>Participating Salon Workers:</strong>
    <?php if (empty($monParticipants)): ?>
      No Salon Worker participation recorded yet.
    <?php else: ?>
      <?php
        $partLabels = array_map(
            static fn(array $p): string => $p['participant_name'] . ' (' . $p['position_snapshot'] . ')',
            $monParticipants
        );
      ?>
      <?= e(implode(', ', $partLabels)) ?>
    <?php endif; ?>
  </p>

  <?php if (empty($monServices)): ?>
    <p class="muted">No performed services have been seeded for this appointment yet.</p>
  <?php else: ?>
    <table>
      <thead>
        <tr>
          <th>Pet</th>
          <th>Service</th>
          <th>Current Status</th>
          <?php if ($canCorrectHere): ?>
            <th>Receptionist Correction</th>
          <?php endif; ?>
        </tr>
      </thead>
      <tbody>
        <?php foreach ($monServices as $ms): ?>
          <?php
            $msId = (int)$ms['performed_service_id'];
            $msStatus = (string)($ms['performed_status'] ?? 'pending');
            [$msLabel, $msBadge] = $fmtStatus($msStatus);
            $corrTargets = $canCorrectHere
              ? \App\Services\GroomingWorkflowService::allowedReceptionistCorrectionTargets($msStatus)
              : [];
          ?>
          <tr>
            <td><strong><?= e($ms['pet_name']) ?></strong></td>
            <td><?= e($ms['service_name']) ?></td>
            <td><span class="status <?= e($msBadge) ?>"><?= e($msLabel) ?></span></td>
            <?php if ($canCorrectHere): ?>
              <td>
                <?php if (!empty($corrTargets)): ?>
                  <form method="post"
                        action="/grooming/receptionist/appointments/<?= (int)$a['appointment_id'] ?>/services/correct"
                        class="row"
                        style="gap: 0.4rem; align-items: center; flex-wrap: wrap; margin: 0;">
                    <?= \App\Core\CSRF::field() ?>
                    <input type="hidden" name="performed_service_id" value="<?= $msId ?>">
                    <input type="hidden" name="return_to" value="/staff/appointments/<?= (int)$a['appointment_id'] ?>">
                    <select name="target_status" required style="font-size: 0.84rem; padding: 0.3rem 0.5rem;">
                      <option value="in_progress">In Progress</option>
                      <option value="pending">Pending</option>
                    </select>
                    <input type="text"
                           name="correction_reason"
                           required
                           maxlength="500"
                           placeholder="Correction reason (required)"
                           style="width: 210px; font-size: 0.84rem; padding: 0.3rem 0.5rem;">
                    <button class="btn secondary btn-sm" type="submit">Apply Correction</button>
                  </form>
                <?php else: ?>
                  <span class="caption muted">No correction available</span>
                <?php endif; ?>
              </td>
            <?php endif; ?>
          </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  <?php endif; ?>

  <h3 style="margin-top: 1.25rem; margin-bottom: 0.5rem; font-size: 1rem;">Progress History</h3>
  <?php if (empty($monHistory)): ?>
    <p class="caption muted" style="margin: 0;">No service progress transitions recorded yet.</p>
  <?php else: ?>
    <table>
      <thead>
        <tr>
          <th>Timestamp (UTC)</th>
          <th>Service</th>
          <th>Transition</th>
          <th>Actor</th>
          <th>Type</th>
          <th>Reason / Notes</th>
        </tr>
      </thead>
      <tbody>
        <?php foreach ($monHistory as $he): ?>
          <?php
            [$prevLbl] = $fmtStatus($he['previous_status'] ?? null);
            [$newLbl, $newBdg] = $fmtStatus($he['new_status'] ?? 'pending');
          ?>
          <tr>
            <td class="tabular"><?= e($he['created_at']) ?></td>
            <td><strong><?= e($he['service_name']) ?></strong> <span class="caption muted">(<?= e($he['pet_name']) ?>)</span></td>
            <td><?= $he['previous_status'] !== null ? e($prevLbl) . ' &rarr; ' : '' ?><span class="status <?= e($newBdg) ?>"><?= e($newLbl) ?></span></td>
            <td><?= e($he['actor_name']) ?> <span class="caption muted">(<?= e($he['actor_position_snapshot']) ?>)</span></td>
            <td>
              <?php if (!empty($he['is_correction'])): ?>
                <span class="status warn">Correction</span>
              <?php else: ?>
                <span class="caption muted">Progress Update</span>
              <?php endif; ?>
            </td>
            <td>
              <?php if (!empty($he['correction_reason'])): ?>
                <strong>Reason:</strong> <?= e($he['correction_reason']) ?>
              <?php elseif (!empty($he['notes'])): ?>
                <?= e($he['notes']) ?>
              <?php else: ?>
                <span class="caption muted">&mdash;</span>
              <?php endif; ?>
            </td>
          </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  <?php endif; ?>
</div>
<?php endif; ?>

<div class="card" style="margin-top: 1.5rem;">
  <h2 style="margin-top: 0;">Process request</h2>
  <?php if ($next): ?>
    <form method="post" action="/staff/appointments/<?= (int)$a['appointment_id'] ?>/status" class="row" style="margin-bottom: 0.75rem;">
      <?= \App\Core\CSRF::field() ?>
      <?php foreach ($next as $n): ?><button class="btn <?= in_array($n, ['Rejected', 'Cancelled', 'No-Show']) ? 'danger' : '' ?>" type="submit" name="status" value="<?= e($n) ?>"><?= e($n) ?></button><?php endforeach; ?>
    </form>
    <p class="muted">Confirming records acceptance only. Employee and facility scheduling are not implemented yet.</p>
  <?php else: ?>
    <p class="muted">No further receptionist actions for this status.</p>
  <?php endif; ?>
</div>
<?php endif; ?>
