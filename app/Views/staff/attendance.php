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
    \App\Services\EmployeeAttendanceService::STATUS_CHECKED_OUT => 'neutral',
    default => 'warn',
};
$isSystemAdminOperational = !empty($isSystemAdminOperational);
$submittedInterfaceKey = (string)($submittedInterfaceKey ?? '');
$attributedRoleLabel = (string)($attributedRoleLabel ?? '');
$isReceptionistView = !empty($isReceptionistView);
$approvedAttendanceDates = is_array($approvedAttendanceDates ?? null)
    ? array_values(array_unique(array_filter(array_map('strval', $approvedAttendanceDates))))
    : [];
?>

<?php if ($isReceptionistView && empty($isSystemAdminExempt)): ?>
  <?php
  $approvedSet = array_flip($approvedAttendanceDates);
  $hasValidBusinessDate = is_string($businessDate) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $businessDate) === 1;
  $calYear = 0;
  $calMonth = 0;
  $calMonthLabel = '';
  $calFirstDow = 0;
  $calDaysInMonth = 0;
  $calMonthApprovedCount = 0;
  if ($hasValidBusinessDate) {
      [$calYearStr, $calMonthStr] = explode('-', $businessDate);
      $calYear = (int)$calYearStr;
      $calMonth = (int)$calMonthStr;
      $calFirstDt = \DateTimeImmutable::createFromFormat(
          '!Y-m-d',
          sprintf('%04d-%02d-01', $calYear, $calMonth),
          new \DateTimeZone('UTC')
      );
      if ($calFirstDt instanceof \DateTimeImmutable) {
          $calMonthLabel = $calFirstDt->format('F Y');
          $calFirstDow = (int)$calFirstDt->format('w'); // 0 = Sun .. 6 = Sat
          $calDaysInMonth = (int)$calFirstDt->format('t');
          $monthPrefix = sprintf('%04d-%02d-', $calYear, $calMonth);
          foreach ($approvedAttendanceDates as $ad) {
              if (str_starts_with($ad, $monthPrefix)) {
                  $calMonthApprovedCount++;
              }
          }
      } else {
          $hasValidBusinessDate = false;
      }
  }
  ?>

  <div class="att-rec-page">
    <header class="att-rec-header">
      <h1 class="att-rec-title">My Attendance</h1>
      <div class="att-rec-header-actions">
        <?php if (!empty($isUnitBusinessManager)): ?>
          <a href="/manager/attendance" class="btn secondary btn-sm">Manager Attendance Console &rarr;</a>
        <?php endif; ?>
        <?php if ($todayRequest === null && $todayAttendance === null): ?>
          <button type="button"
                  class="btn primary btn-sm"
                  data-modal-open="receptionist-checkin-request-modal">
            Submit Check-In Request
          </button>
        <?php elseif ($todayRequest !== null): ?>
          <?php
          $reqStatus = (string)$todayRequest['request_status'];
          $reqBadge = $reqStatus === 'approved' ? 'ok' : ($reqStatus === 'rejected' ? 'err' : 'warn');
          ?>
          <span class="status <?= $reqBadge ?>">Request <?= e(ucfirst($reqStatus)) ?></span>
        <?php else: ?>
          <span class="status <?= $statusBadgeClass ?>"><?= e($currentStatusLabel) ?></span>
        <?php endif; ?>
      </div>
    </header>

    <?php if ($todayRequest !== null): ?>
      <?php
      $reqStatus = (string)$todayRequest['request_status'];
      $formatAttDateTime = static function (?string $raw): string {
          $val = trim((string)$raw);
          if ($val === '') {
              return '';
          }
          $ts = strtotime($val);
          return $ts !== false ? date('M j, Y · g:i A', $ts) : $val;
      };
      ?>
      <div class="att-rec-status-bar">
        <?php if ($reqStatus === 'pending'): ?>
          <span class="caption muted">
            Today's check-in request is pending Business Manager approval (submitted <?= e($formatAttDateTime((string)($todayRequest['requested_at'] ?? ''))) ?>).
          </span>
        <?php elseif ($reqStatus === 'approved'): ?>
          <span class="caption muted">
            Today's check-in was approved by <strong><?= e((string)($todayRequest['decided_by_name'] ?? 'Business Manager')) ?></strong>
            on <?= e($formatAttDateTime((string)($todayRequest['decided_at'] ?? ''))) ?>.
          </span>
        <?php else: ?>
          <span class="caption att-rejected-note" style="margin: 0;">
            Your check-in request for <?= e((string)$todayRequest['attendance_date']) ?> was rejected by
            <strong><?= e((string)($todayRequest['decided_by_name'] ?? 'Business Manager')) ?></strong>.
            <?php if (!empty($todayRequest['decision_note'])): ?>
              Note: <?= e((string)$todayRequest['decision_note']) ?>
            <?php endif; ?>
          </span>
        <?php endif; ?>
      </div>
    <?php endif; ?>

    <?php if ($hasValidBusinessDate): ?>
      <section class="att-cal att-cal-page"
               aria-label="Attendance History Calendar"
               data-att-calendar
               data-business-date="<?= e($businessDate) ?>"
               data-timezone="<?= e((string)($window['timezone_name'] ?? '')) ?>"
               data-initial-year="<?= $calYear ?>"
               data-initial-month="<?= $calMonth ?>">
        <script type="application/json" data-att-approved-dates><?= json_encode($approvedAttendanceDates, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?></script>

        <div class="att-cal-toolbar">
          <div class="att-cal-heading" aria-live="polite">
            <h2 class="att-cal-month-title" data-att-cal-month-label><?= e($calMonthLabel) ?></h2>
          </div>
          <div class="att-cal-nav-group">
            <button type="button"
                    class="btn ghost btn-sm att-cal-nav-btn"
                    data-att-cal-prev
                    aria-label="Previous month">&lsaquo;</button>
            <button type="button"
                    class="btn ghost btn-sm att-cal-nav-btn"
                    data-att-cal-next
                    aria-label="Next month">&rsaquo;</button>
          </div>
        </div>

        <div class="att-cal-weekdays" aria-hidden="true">
          <span>Sun</span>
          <span>Mon</span>
          <span>Tue</span>
          <span>Wed</span>
          <span>Thu</span>
          <span>Fri</span>
          <span>Sat</span>
        </div>

        <div class="att-cal-grid" role="grid" aria-label="Monthly attendance calendar" data-att-cal-grid>
          <?php for ($i = 0; $i < $calFirstDow; $i++): ?>
            <div class="att-cal-cell is-empty" aria-hidden="true"></div>
          <?php endfor; ?>
          <?php for ($day = 1; $day <= $calDaysInMonth; $day++): ?>
            <?php
            $isoDate = sprintf('%04d-%02d-%02d', $calYear, $calMonth, $day);
            $isApproved = isset($approvedSet[$isoDate]);
            $isToday = $isoDate === $businessDate;
            $cellClasses = 'att-cal-cell';
            if ($isApproved) {
                $cellClasses .= ' is-attended';
            }
            if ($isToday) {
                $cellClasses .= ' is-today';
            }
            $ariaLabel = $calMonthLabel !== ''
                ? (explode(' ', $calMonthLabel)[0] . ' ' . $day . ', ' . $calYear . ($isApproved ? ' — Approved attendance' : ''))
                : $isoDate;
            ?>
            <div class="<?= $cellClasses ?>"
                 role="gridcell"
                 data-date="<?= e($isoDate) ?>"
                 aria-label="<?= e($ariaLabel) ?>">
              <span><?= $day ?></span>
            </div>
          <?php endfor; ?>
        </div>

        <div class="att-cal-footer">
          <div class="att-cal-legend">
            <span class="att-cal-legend-item">
              <span class="att-cal-swatch is-attended" aria-hidden="true"></span>
              <span>Approved attendance</span>
            </span>
            <span class="att-cal-legend-item">
              <span class="att-cal-swatch is-today" aria-hidden="true"></span>
              <span>Today</span>
            </span>
          </div>
        </div>
      </section>
    <?php else: ?>
      <div class="alert alert-warning" style="margin: 0;">
        Attendance history calendar is unavailable until the business unit timezone is configured.
      </div>
    <?php endif; ?>
  </div>

  <!-- Check-In Request Pop-Up Modal (Optional Note) -->
  <?php if ($todayRequest === null && $todayAttendance === null): ?>
    <dialog id="receptionist-checkin-request-modal"
            class="modal att-checkin-modal"
            aria-labelledby="att-checkin-modal-title">
      <div class="modal-head">
        <h3 id="att-checkin-modal-title">Submit Check-In Request</h3>
        <button type="button"
                class="btn ghost btn-sm"
                data-modal-close
                aria-label="Close check-in request modal">Close</button>
      </div>
      <div class="modal-body">
        <form method="post" action="/staff/attendance/request" class="att-checkin-form">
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
          <div class="att-modal-actions">
            <button type="button" class="btn ghost btn-sm" data-modal-close>Cancel</button>
            <button type="submit" class="btn primary btn-sm">Submit Check-In Request</button>
          </div>
        </form>
      </div>
    </dialog>
  <?php endif; ?>
  <?php return; ?>
<?php endif; ?>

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
          <?php if (!empty($todayAttendance['approved_by_status']) && (string)$todayAttendance['approved_by_status'] !== 'active'): ?>
            <span>(Inactive)</span>
          <?php endif; ?>
          (<?= ($todayAttendance['source'] ?? '') === 'manager_self_confirm' ? 'Business Manager Self-Confirmation' : 'Manager Approved' ?>)
        </div>
        <?php if (!empty($todayAttendance['check_out_time'])): ?>
          <div class="caption muted" style="margin-top: 0.35rem;">
            Checked out at (UTC): <strong><?= e((string)$todayAttendance['check_out_time']) ?></strong>
            (<?= ($todayAttendance['check_out_type'] ?? '') === 'MANUAL_EARLY' ? 'Early Check-Out by Business Manager' : 'Auto Check-Out' ?>)
            <?php if (!empty($todayAttendance['checked_out_by_name'])): ?>
              &middot; By <strong><?= e((string)$todayAttendance['checked_out_by_name']) ?></strong>
            <?php endif; ?>
            <?php if (!empty($todayAttendance['check_out_reason'])): ?>
              &middot; Reason: <?= e((string)$todayAttendance['check_out_reason']) ?>
            <?php endif; ?>
          </div>
        <?php endif; ?>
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

<?php
$staffAttBaseQuery = [];
foreach (['req_page', 'att_page'] as $pk) {
    if (isset($_GET[$pk]) && ctype_digit((string)$_GET[$pk]) && (int)$_GET[$pk] > 1) {
        $staffAttBaseQuery[$pk] = (int)$_GET[$pk];
    }
}
$reqPagination = \App\Core\Pagination::resolve(count($recentRequests), \App\Core\Pagination::parsePage($_GET['req_page'] ?? 1), 8);
$recentRequestsPage = array_slice($recentRequests, (int)$reqPagination['offset'], (int)$reqPagination['per_page']);

$attPagination = \App\Core\Pagination::resolve(count($recentAttendances), \App\Core\Pagination::parsePage($_GET['att_page'] ?? 1), 8);
$recentAttendancesPage = array_slice($recentAttendances, (int)$attPagination['offset'], (int)$attPagination['per_page']);
?>
<div class="grid grid-2" style="gap: 1.5rem; align-items: start;">
  <!-- Recent Check-In Request History -->
  <section class="card">
    <h2 style="margin: 0 0 0.25rem 0; font-size: 1.1rem;">Recent Check-In Requests</h2>
    <?php if (empty($recentRequestsPage)): ?>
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
            <?php foreach ($recentRequestsPage as $req): ?>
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
      <?php
      $pagination = $reqPagination;
      $paginationBasePath = '/staff/attendance';
      $paginationQuery = $staffAttBaseQuery;
      unset($paginationQuery['req_page']);
      $paginationPageParam = 'req_page';
      $paginationAriaLabel = 'Recent check-in requests pagination';
      require APP_ROOT . '/app/Views/partials/pagination.php';
      ?>
    <?php endif; ?>
  </section>

  <!-- Recent Approved Attendance History -->
  <section class="card">
    <h2 style="margin: 0 0 0.25rem 0; font-size: 1.1rem;">Attendance History</h2>
    <?php if (empty($recentAttendancesPage)): ?>
      <div class="empty">No approved attendance records yet.</div>
    <?php else: ?>
      <div class="table-wrap">
        <table>
          <thead>
            <tr>
              <th>Business Date</th>
              <th>Status</th>
              <th>Checked In (UTC)</th>
              <th>Checked Out (UTC)</th>
              <th>Confirmed By</th>
            </tr>
          </thead>
          <tbody>
            <?php foreach ($recentAttendancesPage as $att): ?>
              <?php
              $isCheckedOutRow = !empty($att['check_out_time']);
              $aSt = $isCheckedOutRow
                  ? \App\Services\EmployeeAttendanceService::STATUS_CHECKED_OUT
                  : (string)$att['attendance_status'];
              $aCls = $aSt === 'free' ? 'ok' : ($aSt === 'checked_out' ? 'neutral' : 'info');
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
                <td class="caption muted">
                  <?php if ($isCheckedOutRow): ?>
                    <?= e((string)$att['check_out_time']) ?>
                    <div><?= ($att['check_out_type'] ?? '') === 'MANUAL_EARLY' ? 'Manual Early' : 'Auto' ?></div>
                  <?php else: ?>
                    —
                  <?php endif; ?>
                </td>
                <td class="caption">
                  <?= e((string)($att['approved_by_name'] ?? 'Business Manager')) ?>
                  <?php if (!empty($att['approved_by_status']) && (string)$att['approved_by_status'] !== 'active'): ?>
                    <span class="muted">(Inactive)</span>
                  <?php endif; ?>
                </td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
      <?php
      $pagination = $attPagination;
      $paginationBasePath = '/staff/attendance';
      $paginationQuery = $staffAttBaseQuery;
      unset($paginationQuery['att_page']);
      $paginationPageParam = 'att_page';
      $paginationAriaLabel = 'Attendance history pagination';
      require APP_ROOT . '/app/Views/partials/pagination.php';
      ?>
    <?php endif; ?>
  </section>
</div>
