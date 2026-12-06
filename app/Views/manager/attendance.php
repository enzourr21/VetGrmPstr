<?php
require __DIR__ . '/_nav.php';
$overview = $overview ?? [];
$window = $overview['window'] ?? [];
$businessDate = $overview['business_date'] ?? null;
$pendingToday = $overview['pending_today'] ?? [];
$stalePending = $overview['stale_pending'] ?? [];
$recentDecided = $overview['recent_decided'] ?? [];
$roster = $overview['roster'] ?? [];
$actorUid = (int)($actorUid ?? 0);
$actorEmployeeId = (int)($actorEmployeeId ?? 0);
$canSelfConfirm = !empty($canSelfConfirm);
$managerOwnSnapshot = $managerOwnSnapshot ?? null;

$actionBase = !empty($isSuper)
    ? ('/manager/units/' . (int)$unitId . '/attendance')
    : '/manager/attendance';
?>

<div class="page-head" style="display: flex; justify-content: space-between; align-items: flex-start; flex-wrap: wrap; gap: 1rem;">
  <div>
    <p class="eyebrow"><?= e((string)$unitName) ?> Personnel</p>
    <h1>Employee Attendance</h1>
    <p class="muted">
      Review daily check-in requests and view attendance status for <strong><?= e((string)$unitName) ?></strong>.
      <?php if ($businessDate !== null): ?>
        Business Date: <strong><?= e($businessDate) ?></strong>
        <?php if (!empty($window['timezone_name'])): ?>
          (<?= e((string)$window['timezone_name']) ?>)
        <?php endif; ?>
      <?php endif; ?>
    </p>
  </div>
  <div class="row" style="gap: 0.5rem;">
    <a href="/manager/employees<?= $unitQuery ?>" class="btn secondary btn-sm">Employee Roster &rarr;</a>
  </div>
</div>

<?php if (empty($window['valid'])): ?>
  <div class="alert alert-warning" style="margin-bottom: 1.5rem;">
    <strong>Attendance Window Closed / Unavailable:</strong>
    <?= e((string)($window['error'] ?? 'Operating hours or timezone configuration is unavailable.')) ?>
  </div>
<?php else: ?>
  <div class="alert alert-info" style="margin-bottom: 1.5rem;">
    <strong>Open Operating Window (<?= e((string)$window['day_name']) ?>):</strong>
    <?= e(date('g:i A', strtotime((string)$window['open_time']))) ?> &ndash; <?= e(date('g:i A', strtotime((string)$window['close_time']))) ?>
    (<?= e((string)$window['timezone_name']) ?>). Approvals and rejections must occur on the same business day within operating hours.
  </div>
<?php endif; ?>

<?php if ($canSelfConfirm && is_array($managerOwnSnapshot)): ?>
  <?php
  $ownStatus = (string)($managerOwnSnapshot['current_status'] ?? 'not_checked_in');
  $ownLabel = (string)($managerOwnSnapshot['current_status_label'] ?? 'Not Checked-in');
  $ownAtt = $managerOwnSnapshot['today_attendance'] ?? null;
  $ownReq = $managerOwnSnapshot['today_request'] ?? null;
  $ownBadge = $ownStatus === 'free' ? 'ok' : ($ownStatus === 'occupied_on_duty' ? 'info' : 'warn');
  ?>
  <section class="card" style="margin-bottom: 1.5rem;">
    <div class="row" style="justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 1rem;">
      <div>
        <div class="row" style="gap: 0.6rem; align-items: center;">
          <h2 style="margin: 0; font-size: 1.1rem;">My Business Manager Attendance</h2>
          <span class="status <?= $ownBadge ?>"><?= e($ownLabel) ?></span>
        </div>
        <p class="caption muted" style="margin: 0.25rem 0 0 0;">
          Dedicated self-confirmation for your own attendance in <strong><?= e((string)$unitName) ?></strong> during configured operating hours.
        </p>
      </div>
      <?php if ($ownAtt === null && $ownReq === null && !empty($window['valid'])): ?>
        <form method="post" action="<?= e($actionBase . '/self-confirm') ?>" style="margin: 0;">
          <?= \App\Core\CSRF::field() ?>
          <button type="submit" class="btn primary btn-sm">Confirm My Attendance (Free)</button>
        </form>
      <?php elseif ($ownAtt !== null): ?>
        <span class="caption muted">Confirmed at <?= e((string)$ownAtt['checked_in_at']) ?> UTC</span>
      <?php elseif ($ownReq !== null): ?>
        <span class="caption muted">Today's request status: <?= e(ucfirst((string)$ownReq['request_status'])) ?></span>
      <?php endif; ?>
    </div>
  </section>
<?php endif; ?>

<!-- Pending Requests for Today -->
<section class="card" style="margin-bottom: 1.5rem;">
  <div class="row" style="justify-content: space-between; align-items: baseline; margin-bottom: 1rem;">
    <div>
      <h2 style="margin: 0;">Pending Check-In Requests Today (<?= count($pendingToday) ?>)</h2>
      <p class="caption muted" style="margin: 0.2rem 0 0 0;">Approving a request creates the employee's daily attendance record and sets their status to <strong>Free</strong>.</p>
    </div>
  </div>

  <?php if (empty($pendingToday)): ?>
    <div class="empty">No pending check-in requests for today.</div>
  <?php else: ?>
    <div class="table-wrap">
      <table>
        <thead>
          <tr>
            <th>Employee</th>
            <th>Position</th>
            <th>Requested (UTC)</th>
            <th>Note</th>
            <th>Decision</th>
          </tr>
        </thead>
        <tbody>
          <?php foreach ($pendingToday as $req): ?>
            <?php
            $rid = (int)$req['request_id'];
            $isOwnRequest = ((int)$req['requested_by_user_id'] === $actorUid)
                || ($actorEmployeeId > 0 && (int)$req['employee_id'] === $actorEmployeeId);
            ?>
            <tr>
              <td>
                <strong><?= e((string)$req['first_name'] . ' ' . (string)$req['last_name']) ?></strong>
                <div class="caption muted">EMP-<?= str_pad((string)$req['employee_id'], 4, '0', STR_PAD_LEFT) ?> &middot; <?= e((string)$req['employee_email']) ?></div>
              </td>
              <td><?= e((string)$req['position']) ?></td>
              <td class="caption muted"><?= e((string)$req['requested_at']) ?></td>
              <td class="caption"><?= e((string)($req['request_note'] ?: '—')) ?></td>
              <td>
                <?php if ($isOwnRequest): ?>
                  <span class="caption muted">Self-approval is not permitted through employee approvals.</span>
                <?php elseif (empty($window['valid'])): ?>
                  <span class="caption muted">Decisions closed outside operating hours.</span>
                <?php else: ?>
                  <div class="row" style="gap: 0.5rem; align-items: center; flex-wrap: wrap;">
                    <form method="post" action="<?= e($actionBase . '/requests/' . $rid . '/approve') ?>" style="margin: 0;">
                      <?= \App\Core\CSRF::field() ?>
                      <button type="submit" class="btn primary btn-sm">Approve</button>
                    </form>
                    <form method="post" action="<?= e($actionBase . '/requests/' . $rid . '/reject') ?>" class="row" style="margin: 0; gap: 0.35rem; align-items: center;">
                      <?= \App\Core\CSRF::field() ?>
                      <input type="text" name="decision_note" maxlength="255" placeholder="Optional rejection note" style="width: 170px; padding: 0.3rem 0.5rem; font-size: 0.85rem;">
                      <button type="submit" class="btn danger btn-sm">Reject</button>
                    </form>
                  </div>
                <?php endif; ?>
              </td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  <?php endif; ?>
</section>

<!-- Today's Unit Attendance Status Roster -->
<section class="card" style="margin-bottom: 1.5rem;">
  <div class="row" style="justify-content: space-between; align-items: baseline; margin-bottom: 1rem;">
    <div>
      <h2 style="margin: 0;">Today's Unit Attendance Status (<?= count($roster) ?>)</h2>
      <p class="caption muted" style="margin: 0.2rem 0 0 0;">All active employees in <?= e((string)$unitName) ?>. Employees without approved attendance today appear as <strong>Not Checked-in</strong>.</p>
    </div>
  </div>

  <?php if (empty($roster)): ?>
    <div class="empty">No active employees found for this business unit.</div>
  <?php else: ?>
    <div class="table-wrap">
      <table>
        <thead>
          <tr>
            <th>Employee</th>
            <th>Position</th>
            <th>Attendance Status</th>
            <th>Request Status</th>
            <th>Checked In (UTC)</th>
          </tr>
        </thead>
        <tbody>
          <?php foreach ($roster as $empRow): ?>
            <?php
            $effSt = (string)$empRow['effective_status'];
            $effCls = $effSt === 'free' ? 'ok' : ($effSt === 'occupied_on_duty' ? 'info' : 'warn');
            $reqSt = (string)($empRow['today_request_status'] ?? '');
            ?>
            <tr>
              <td>
                <strong><?= e((string)$empRow['first_name'] . ' ' . (string)$empRow['last_name']) ?></strong>
                <div class="caption muted">EMP-<?= str_pad((string)$empRow['employee_id'], 4, '0', STR_PAD_LEFT) ?></div>
              </td>
              <td><?= e((string)$empRow['position']) ?></td>
              <td><span class="status <?= $effCls ?>"><?= e((string)$empRow['effective_status_label']) ?></span></td>
              <td class="caption">
                <?php if ($reqSt !== ''): ?>
                  <span class="status <?= $reqSt === 'approved' ? 'ok' : ($reqSt === 'rejected' ? 'err' : 'warn') ?>"><?= e(ucfirst($reqSt)) ?></span>
                <?php elseif (($empRow['source'] ?? '') === 'manager_self_confirm'): ?>
                  <span class="muted">Manager Self-Confirmed</span>
                <?php else: ?>
                  <span class="muted">No request today</span>
                <?php endif; ?>
              </td>
              <td class="caption muted"><?= e((string)($empRow['checked_in_at'] ?? '—')) ?></td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  <?php endif; ?>
</section>

<?php if (!empty($stalePending)): ?>
  <section class="card" style="margin-bottom: 1.5rem;">
    <h2 style="margin: 0 0 0.25rem 0; font-size: 1.05rem;">Expired Unapproved Requests from Previous Business Days (<?= count($stalePending) ?>)</h2>
    <p class="caption muted" style="margin: 0 0 0.85rem 0;">Preserved for audit history. Because decisions must occur on the same business day, these requests can no longer be approved or rejected.</p>
    <div class="table-wrap">
      <table>
        <thead>
          <tr>
            <th>Business Date</th>
            <th>Employee</th>
            <th>Position</th>
            <th>Requested (UTC)</th>
            <th>Status</th>
          </tr>
        </thead>
        <tbody>
          <?php foreach ($stalePending as $sp): ?>
            <tr>
              <td><strong><?= e((string)$sp['attendance_date']) ?></strong></td>
              <td><?= e((string)$sp['first_name'] . ' ' . (string)$sp['last_name']) ?></td>
              <td><?= e((string)$sp['position']) ?></td>
              <td class="caption muted"><?= e((string)$sp['requested_at']) ?></td>
              <td><span class="status neutral">Pending (Expired)</span></td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  </section>
<?php endif; ?>

<!-- Recent Decisions History -->
<section class="card">
  <h2 style="margin: 0 0 0.25rem 0; font-size: 1.1rem;">Recent Attendance Request Decisions</h2>
  <p class="caption muted" style="margin: 0 0 1rem 0;">Historical log of approved and rejected requests for <?= e((string)$unitName) ?>.</p>
  <?php if (empty($recentDecided)): ?>
    <div class="empty">No attendance decisions recorded yet.</div>
  <?php else: ?>
    <div class="table-wrap">
      <table>
        <thead>
          <tr>
            <th>Business Date</th>
            <th>Employee</th>
            <th>Decision</th>
            <th>Decided By</th>
            <th>Decided (UTC)</th>
            <th>Note</th>
          </tr>
        </thead>
        <tbody>
          <?php foreach ($recentDecided as $dec): ?>
            <?php $dSt = (string)$dec['request_status']; ?>
            <tr>
              <td><strong><?= e((string)$dec['attendance_date']) ?></strong></td>
              <td><?= e((string)$dec['first_name'] . ' ' . (string)$dec['last_name']) ?></td>
              <td><span class="status <?= $dSt === 'approved' ? 'ok' : 'err' ?>"><?= e(ucfirst($dSt)) ?></span></td>
              <td class="caption"><?= e((string)($dec['decided_by_name'] ?? 'Business Manager')) ?></td>
              <td class="caption muted"><?= e((string)($dec['decided_at'] ?? '—')) ?></td>
              <td class="caption"><?= e((string)($dec['decision_note'] ?: '—')) ?></td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  <?php endif; ?>
</section>
