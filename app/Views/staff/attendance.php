<?php
$emp = $emp ?? [];
$snapshot = $snapshot ?? [];
$window = $snapshot['window'] ?? [];
$businessDate = $snapshot['business_date'] ?? null;
$currentStatus = (string)($snapshot['current_status'] ?? \App\Services\EmployeeAttendanceService::STATUS_NOT_CHECKED_IN);
$currentStatusLabel = (string)($snapshot['current_status_label'] ?? 'Not Checked-in');
$todayAttendance = $snapshot['today_attendance'] ?? null;
$todayRequest = $snapshot['today_request'] ?? null;
$canSubmitToday = !empty($snapshot['can_submit_today']);
$recentRequests = $snapshot['recent_requests'] ?? [];
$recentAttendances = $snapshot['recent_attendances'] ?? [];

$statusBadgeClass = match ($currentStatus) {
    \App\Services\EmployeeAttendanceService::STATUS_FREE => 'ok',
    \App\Services\EmployeeAttendanceService::STATUS_OCCUPIED_ON_DUTY => 'info',
    default => 'warn',
};
$isSystemAdminOperational = !empty($isSystemAdminOperational);
$submittedInterfaceKey = (string)($submittedInterfaceKey ?? '');
$attributedRoleLabel = (string)($attributedRoleLabel ?? '');
?>

<div class="page-head" style="margin-bottom: 1.5rem; display: flex; justify-content: space-between; align-items: flex-start; flex-wrap: wrap; gap: 1rem;">
  <div>
    <p class="eyebrow">
      <?= e((string)($emp['business_unit_name'] ?? 'Employee Workspace')) ?>
      <?php if ($isSystemAdminOperational && $attributedRoleLabel !== ''): ?>
        &middot; <?= e($attributedRoleLabel) ?>
      <?php endif; ?>
      Attendance
    </p>
    <h1>My Attendance</h1>
    <p class="muted">
      <?php if (!empty($isSystemAdminExempt)): ?>
        Switch to an operational interface (such as Delivery Personnel, Receptionist, Veterinarian, or Salon Worker) to submit an operational attendance request.
      <?php elseif ($isSystemAdminOperational && $attributedRoleLabel !== ''): ?>
        Submit a daily check-in request attributed to <strong><?= e($attributedRoleLabel) ?></strong> for
        <strong><?= e((string)($emp['business_unit_name'] ?? '')) ?></strong>.
      <?php else: ?>
        Submit your daily check-in request and track manager approval and attendance status for
        <strong><?= e((string)($emp['business_unit_name'] ?? '')) ?></strong>.
      <?php endif; ?>
    </p>
  </div>
  <?php if (!empty($isUnitBusinessManager)): ?>
    <div class="row" style="gap: 0.5rem;">
      <a href="/manager/attendance" class="btn secondary btn-sm">Manager Attendance Console &rarr;</a>
    </div>
  <?php endif; ?>
</div>

<?php if (!empty($isSystemAdminExempt)): ?>
  <section class="card">
    <div class="alert alert-info" style="margin: 0;">
      <strong>System Administrator Access:</strong> Select an operational interface via Switch Interface to submit an attendance request attributed to that interface.
    </div>
  </section>
  <?php return; ?>
<?php endif; ?>

<div class="grid grid-2" style="gap: 1.5rem; margin-bottom: 1.5rem; align-items: start;">
  <!-- Current Daily Attendance Status -->
  <section class="card">
    <span class="caption muted" style="text-transform: uppercase; font-weight: 600;">Current Daily Attendance Status</span>
    <div style="margin-top: 0.5rem; display: flex; align-items: center; gap: 0.75rem; flex-wrap: wrap;">
      <span class="status <?= $statusBadgeClass ?>" style="font-size: 0.95rem;"><?= e($currentStatusLabel) ?></span>
      <?php if ($businessDate !== null): ?>
        <span class="caption muted">
          Business Date: <strong><?= e($businessDate) ?></strong>
          <?php if (!empty($window['timezone_name'])): ?>
            (<?= e((string)$window['timezone_name']) ?>)
          <?php endif; ?>
        </span>
      <?php endif; ?>
    </div>

    <?php if (!empty($window['open_time']) && !empty($window['close_time']) && !empty($window['day_name'])): ?>
      <p class="caption muted" style="margin: 0.75rem 0 0 0;">
        Today's Operating Hours (<?= e((string)$window['day_name']) ?>):
        <strong><?= e(date('g:i A', strtotime((string)$window['open_time']))) ?> &ndash; <?= e(date('g:i A', strtotime((string)$window['close_time']))) ?></strong>
      </p>
    <?php elseif (!empty($window['error'])): ?>
      <div class="alert alert-warning" style="margin-top: 0.75rem; padding: 0.65rem 0.85rem; font-size: 0.875rem;">
        <?= e((string)$window['error']) ?>
      </div>
    <?php endif; ?>

    <?php if ($todayAttendance !== null): ?>
      <div style="margin-top: 0.85rem; padding-top: 0.85rem; border-top: 1px solid var(--line);">
        <div class="caption muted">
          Checked in at (UTC): <strong><?= e((string)$todayAttendance['checked_in_at']) ?></strong>
        </div>
        <div class="caption muted" style="margin-top: 0.2rem;">
          Confirmed by: <strong><?= e((string)($todayAttendance['approved_by_name'] ?? 'Business Manager')) ?></strong>
          (<?= ($todayAttendance['source'] ?? '') === 'manager_self_confirm' ? 'Business Manager Self-Confirmation' : 'Manager Approved' ?>)
        </div>
      </div>
    <?php else: ?>
      <p class="caption muted" style="margin: 0.75rem 0 0 0;">
        Your daily attendance status remains <strong>Not Checked-in</strong> until your Business Manager approves your check-in request.
      </p>
    <?php endif; ?>
  </section>

  <!-- Today's Check-In Request Action / Status -->
  <section class="card">
    <span class="caption muted" style="text-transform: uppercase; font-weight: 600;">Today's Check-In Request</span>

    <?php if ($todayRequest !== null): ?>
      <?php
      $reqStatus = (string)$todayRequest['request_status'];
      $reqBadge = $reqStatus === 'approved' ? 'ok' : ($reqStatus === 'rejected' ? 'err' : 'warn');
      ?>
      <div style="margin-top: 0.5rem;">
        <span class="status <?= $reqBadge ?>"><?= e(ucfirst($reqStatus)) ?></span>
        <span class="caption muted" style="margin-left: 0.5rem;">
          Submitted <?= e((string)$todayRequest['requested_at']) ?> UTC
        </span>
      </div>

      <?php if (!empty($todayRequest['request_note'])): ?>
        <p class="caption" style="margin: 0.6rem 0 0 0;">
          <strong>Your note:</strong> <?= e((string)$todayRequest['request_note']) ?>
        </p>
      <?php endif; ?>

      <?php if ($reqStatus === 'pending'): ?>
        <p class="caption muted" style="margin: 0.6rem 0 0 0;">
          Awaiting decision from your Business Manager during today's operating hours. Submitting a request does not automatically mark you as checked in.
        </p>
      <?php else: ?>
        <div style="margin-top: 0.65rem; padding-top: 0.65rem; border-top: 1px solid var(--line);">
          <div class="caption muted">
            Decided by: <strong><?= e((string)($todayRequest['decided_by_name'] ?? 'Business Manager')) ?></strong>
            at <?= e((string)($todayRequest['decided_at'] ?? '')) ?> UTC
          </div>
          <?php if (!empty($todayRequest['decision_note'])): ?>
            <div class="caption" style="margin-top: 0.25rem;">
              <strong>Manager note:</strong> <?= e((string)$todayRequest['decision_note']) ?>
            </div>
          <?php endif; ?>
          <?php if ($reqStatus === 'rejected'): ?>
            <p class="caption" style="margin: 0.45rem 0 0 0; color: #991b1b;">
              Your check-in request for <?= e((string)$todayRequest['attendance_date']) ?> was rejected. Additional requests cannot be submitted for the rest of today.
            </p>
          <?php endif; ?>
        </div>
      <?php endif; ?>

    <?php elseif ($todayAttendance !== null): ?>
      <p class="caption muted" style="margin: 0.6rem 0 0 0;">
        Your attendance for today is already confirmed (<strong><?= e($currentStatusLabel) ?></strong>).
      </p>

    <?php elseif ($canSubmitToday): ?>
      <form method="post" action="/staff/attendance/request" style="margin-top: 0.75rem; display: flex; flex-direction: column; gap: 0.75rem;">
        <?= \App\Core\CSRF::field() ?>
        <?php if ($isSystemAdminOperational && $submittedInterfaceKey !== ''): ?>
          <input type="hidden" name="submitted_interface" value="<?= e($submittedInterfaceKey) ?>">
        <?php endif; ?>
        <div class="field" style="margin: 0;">
          <label for="attendance-request-note" class="caption" style="display: block; margin-bottom: 0.25rem;">Optional Note for Business Manager</label>
          <input type="text"
                 id="attendance-request-note"
                 name="request_note"
                 maxlength="255"
                 placeholder="e.g., On-site and ready for shift">
        </div>
        <div>
          <button type="submit" class="btn primary btn-sm">Submit Check-In Request</button>
        </div>
      </form>
    <?php else: ?>
      <p class="caption" style="margin: 0.65rem 0 0 0; color: #991b1b;">
        <?= e((string)($window['error'] ?? 'Check-in request submission is currently unavailable.')) ?>
      </p>
    <?php endif; ?>
  </section>
</div>

<div class="grid grid-2" style="gap: 1.5rem; align-items: start;">
  <!-- Recent Check-In Request History -->
  <section class="card">
    <h2 style="margin: 0 0 0.25rem 0; font-size: 1.1rem;">Recent Check-In Requests</h2>
    <?php if (empty($recentRequests)): ?>
      <div class="empty">No attendance check-in requests recorded yet.</div>
    <?php else: ?>
      <div class="table-wrap">
        <table>
          <thead>
            <tr>
              <th>Business Date</th>
              <th>Status</th>
              <th>Requested (UTC)</th>
              <th>Decision</th>
            </tr>
          </thead>
          <tbody>
            <?php foreach ($recentRequests as $req): ?>
              <?php
              $rSt = (string)$req['request_status'];
              $rCls = $rSt === 'approved' ? 'ok' : ($rSt === 'rejected' ? 'err' : 'warn');
              ?>
              <tr>
                <td>
                  <strong><?= e((string)$req['attendance_date']) ?></strong>
                  <?php if (!empty($req['attributed_role'])): ?>
                    <div class="caption muted"><?= e((string)$req['attributed_role']) ?></div>
                  <?php endif; ?>
                </td>
                <td><span class="status <?= $rCls ?>"><?= e(ucfirst($rSt)) ?></span></td>
                <td class="caption muted"><?= e((string)$req['requested_at']) ?></td>
                <td class="caption">
                  <?php if ($rSt === 'pending'): ?>
                    <span class="muted"><?= ($businessDate !== null && (string)$req['attendance_date'] !== $businessDate) ? 'Unapproved (past business day)' : 'Pending' ?></span>
                  <?php else: ?>
                    <div><?= e((string)($req['decided_by_name'] ?? 'Manager')) ?></div>
                    <?php if (!empty($req['decision_note'])): ?>
                      <div class="muted"><?= e((string)$req['decision_note']) ?></div>
                    <?php endif; ?>
                  <?php endif; ?>
                </td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    <?php endif; ?>
  </section>

  <!-- Recent Approved Attendance History -->
  <section class="card">
    <h2 style="margin: 0 0 0.25rem 0; font-size: 1.1rem;">Attendance History</h2>
    <?php if (empty($recentAttendances)): ?>
      <div class="empty">No approved attendance records yet.</div>
    <?php else: ?>
      <div class="table-wrap">
        <table>
          <thead>
            <tr>
              <th>Business Date</th>
              <th>Status</th>
              <th>Checked In (UTC)</th>
              <th>Confirmed By</th>
            </tr>
          </thead>
          <tbody>
            <?php foreach ($recentAttendances as $att): ?>
              <?php
              $aSt = (string)$att['attendance_status'];
              $aCls = $aSt === 'free' ? 'ok' : 'info';
              ?>
              <tr>
                <td>
                  <strong><?= e((string)$att['attendance_date']) ?></strong>
                  <?php if (!empty($att['attributed_role'])): ?>
                    <div class="caption muted"><?= e((string)$att['attributed_role']) ?></div>
                  <?php endif; ?>
                </td>
                <td><span class="status <?= $aCls ?>"><?= e(\App\Services\EmployeeAttendanceService::statusLabel($aSt)) ?></span></td>
                <td class="caption muted"><?= e((string)$att['checked_in_at']) ?></td>
                <td class="caption"><?= e((string)($att['approved_by_name'] ?? 'Business Manager')) ?></td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    <?php endif; ?>
  </section>
</div>
