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

$attBaseQuery = [];
if (!empty($isSuper) && isset($_GET['unit_id']) && ctype_digit((string)$_GET['unit_id'])) {
    $attBaseQuery['unit_id'] = (int)$_GET['unit_id'];
}
foreach (['pending_page', 'roster_page', 'stale_page', 'decisions_page'] as $pk) {
    if (isset($_GET[$pk]) && ctype_digit((string)$_GET[$pk]) && (int)$_GET[$pk] > 1) {
        $attBaseQuery[$pk] = (int)$_GET[$pk];
    }
}

$pendingPagination = \App\Core\Pagination::resolve(count($pendingToday), \App\Core\Pagination::parsePage($_GET['pending_page'] ?? 1), 8);
$pendingPageRows = array_slice($pendingToday, (int)$pendingPagination['offset'], (int)$pendingPagination['per_page']);

$rosterPagination = \App\Core\Pagination::resolve(count($roster), \App\Core\Pagination::parsePage($_GET['roster_page'] ?? 1), 10);
$rosterPageRows = array_slice($roster, (int)$rosterPagination['offset'], (int)$rosterPagination['per_page']);

$stalePagination = \App\Core\Pagination::resolve(count($stalePending), \App\Core\Pagination::parsePage($_GET['stale_page'] ?? 1), 8);
$stalePageRows = array_slice($stalePending, (int)$stalePagination['offset'], (int)$stalePagination['per_page']);

$decisionsPagination = \App\Core\Pagination::resolve(count($recentDecided), \App\Core\Pagination::parsePage($_GET['decisions_page'] ?? 1), 10);
$decisionsPageRows = array_slice($recentDecided, (int)$decisionsPagination['offset'], (int)$decisionsPagination['per_page']);

$formatAttDt = static function (?string $raw): string {
    $val = trim((string)$raw);
    if ($val === '') {
        return '—';
    }
    $ts = strtotime($val);
    return $ts !== false ? date('M j, Y · g:i A', $ts) : $val;
};
?>

<div class="page-head" style="display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 1rem;">
  <div>
    <h1>Employee Attendance</h1>
  </div>
</div>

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
      </div>
      <?php if ($ownAtt === null && $ownReq === null && !empty($window['valid'])): ?>
        <form method="post" action="<?= e($actionBase . '/self-confirm') ?>" style="margin: 0;">
          <?= \App\Core\CSRF::field() ?>
          <button type="submit" class="btn primary btn-sm">Confirm My Attendance (Free)</button>
        </form>
      <?php elseif ($ownAtt !== null): ?>
        <span class="caption muted">Confirmed <?= e($formatAttDt((string)$ownAtt['checked_in_at'])) ?></span>
      <?php elseif ($ownReq !== null): ?>
        <span class="caption muted">Today's request status: <?= e(ucfirst((string)$ownReq['request_status'])) ?></span>
      <?php endif; ?>
    </div>
  </section>
<?php endif; ?>

<!-- Pending Requests for Today -->
<section class="card" style="margin-bottom: 1.5rem;">
  <div class="row" style="justify-content: space-between; align-items: baseline; margin-bottom: 1rem; flex-wrap: wrap; gap: 0.5rem;">
    <h2 style="margin: 0;">Pending Check-In Requests Today</h2>
  </div>

  <?php if (empty($pendingPageRows)): ?>
    <div class="empty">No pending check-in requests for today.</div>
  <?php else: ?>
    <div class="table-wrap">
      <table>
        <thead>
          <tr>
            <th>Employee</th>
            <th>Position</th>
            <th>Requested</th>
            <th>Note</th>
            <th>Decision</th>
          </tr>
        </thead>
        <tbody>
          <?php foreach ($pendingPageRows as $req): ?>
            <?php
            $rid = (int)$req['request_id'];
            $isOwnRequest = empty($isSuper) && (
                ((int)$req['requested_by_user_id'] === $actorUid)
                || ($actorEmployeeId > 0 && (int)$req['employee_id'] === $actorEmployeeId)
            );
            ?>
            <tr>
              <td>
                <strong><?= e((string)$req['first_name'] . ' ' . (string)$req['last_name']) ?></strong>
                <div class="caption muted">EMP-<?= str_pad((string)$req['employee_id'], 4, '0', STR_PAD_LEFT) ?></div>
              </td>
              <td><?= e((string)($req['display_position'] ?? $req['position'])) ?></td>
              <td class="caption muted tabular"><?= e($formatAttDt((string)$req['requested_at'])) ?></td>
              <td class="caption"><?= e((string)($req['request_note'] ?: '—')) ?></td>
              <td>
                <?php if ($isOwnRequest): ?>
                  <span class="caption muted">Self-approval is not permitted through employee approvals.</span>
                <?php elseif (empty($window['valid'])): ?>
                  <span class="caption muted">Decisions closed outside operating hours.</span>
                <?php else: ?>
                  <div class="row" style="gap: 0.5rem; align-items: center; flex-wrap: nowrap;">
                    <form method="post" action="<?= e($actionBase . '/requests/' . $rid . '/approve') ?>" style="margin: 0;">
                      <?= \App\Core\CSRF::field() ?>
                      <button type="submit" class="btn primary btn-sm">Approve</button>
                    </form>
                    <button type="button"
                            class="btn danger btn-sm"
                            data-modal-open="reject-attendance-modal-<?= $rid ?>">Reject</button>
                  </div>
                <?php endif; ?>
              </td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>

    <?php
    $pagination = $pendingPagination;
    $paginationBasePath = $actionBase;
    $paginationQuery = $attBaseQuery;
    unset($paginationQuery['pending_page']);
    $paginationPageParam = 'pending_page';
    $paginationAriaLabel = 'Pending check-in requests pagination';
    require APP_ROOT . '/app/Views/partials/pagination.php';
    ?>

    <?php foreach ($pendingPageRows as $req):
      $rid = (int)$req['request_id'];
      $isOwnRequest = empty($isSuper) && (
          ((int)$req['requested_by_user_id'] === $actorUid)
          || ($actorEmployeeId > 0 && (int)$req['employee_id'] === $actorEmployeeId)
      );
      if ($isOwnRequest || empty($window['valid'])) {
          continue;
      }
      $empFullName = trim((string)$req['first_name'] . ' ' . (string)$req['last_name']);
    ?>
      <dialog id="reject-attendance-modal-<?= $rid ?>" class="modal" aria-labelledby="reject-att-title-<?= $rid ?>">
        <div class="modal-head">
          <h3 id="reject-att-title-<?= $rid ?>">Reject Check-In Request</h3>
          <button type="button" class="btn ghost btn-sm" data-modal-close aria-label="Close dialog">&times;</button>
        </div>
        <div class="modal-body">
          <p class="caption muted" style="margin: 0 0 0.85rem;">Reject check-in request for <strong><?= e($empFullName) ?></strong>.</p>
          <form method="post" action="<?= e($actionBase . '/requests/' . $rid . '/reject') ?>" style="margin: 0;">
            <?= \App\Core\CSRF::field() ?>
            <div class="field" style="margin-bottom: 1rem;">
              <label for="reject-note-<?= $rid ?>" class="caption" style="display: block; margin-bottom: 0.25rem;">Rejection Reason (Optional)</label>
              <input type="text" id="reject-note-<?= $rid ?>" name="decision_note" maxlength="255" placeholder="Optional rejection note">
            </div>
            <div class="row" style="gap: 0.5rem; justify-content: flex-end;">
              <button type="button" class="btn ghost btn-sm" data-modal-close>Cancel</button>
              <button type="submit" class="btn danger btn-sm">Reject Request</button>
            </div>
          </form>
        </div>
      </dialog>
    <?php endforeach; ?>
  <?php endif; ?>
</section>

<!-- Today's Unit Attendance Status Roster -->
<section class="card" style="margin-bottom: 1.5rem;">
  <div class="row" style="justify-content: space-between; align-items: baseline; margin-bottom: 1rem;">
    <div>
      <h2 style="margin: 0;">Today's Unit Attendance Status</h2>
    </div>
  </div>

  <?php if (empty($rosterPageRows)): ?>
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
            <th>Checked In</th>
            <th>Check-Out</th>
          </tr>
        </thead>
        <tbody>
          <?php foreach ($rosterPageRows as $empRow): ?>
            <?php
            $effSt = (string)$empRow['effective_status'];
            $effCls = $effSt === 'free' ? 'ok' : ($effSt === 'occupied_on_duty' ? 'info' : ($effSt === 'checked_out' ? 'neutral' : 'warn'));
            $reqSt = (string)($empRow['today_request_status'] ?? '');
            $attId = (int)($empRow['attendance_id'] ?? 0);
            $hasOpenShift = $attId > 0 && empty($empRow['check_out_time']);
            $hasCheckedOut = $attId > 0 && !empty($empRow['check_out_time']);
            $coType = (string)($empRow['check_out_type'] ?? '');
            $coReason = trim((string)($empRow['check_out_reason'] ?? ''));
            $coByName = trim((string)($empRow['checked_out_by_name'] ?? ''));
            ?>
            <tr>
              <td>
                <strong><?= e((string)$empRow['first_name'] . ' ' . (string)$empRow['last_name']) ?></strong>
                <div class="caption muted">EMP-<?= str_pad((string)$empRow['employee_id'], 4, '0', STR_PAD_LEFT) ?></div>
              </td>
              <td><?= e((string)($empRow['display_position'] ?? $empRow['position'])) ?></td>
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
              <td class="caption muted tabular"><?= e($formatAttDt($empRow['checked_in_at'] ?? null)) ?></td>
              <td class="caption">
                <?php if ($hasOpenShift): ?>
                  <button type="button"
                          class="btn danger btn-sm"
                          data-modal-open="early-checkout-modal-<?= $attId ?>">Early Check-Out</button>
                <?php elseif ($hasCheckedOut): ?>
                  <?php if ($coReason !== ''): ?>
                    <div class="muted" style="margin-bottom: 0.4rem;">Reason: <?= e($coReason) ?></div>
                  <?php endif; ?>
                  <form method="post" action="<?= e($actionBase . '/' . $attId . '/undo-checkout') ?>" style="margin: 0;">
                    <?= \App\Core\CSRF::field() ?>
                    <button type="submit" class="btn secondary btn-sm">Undo Check-Out</button>
                  </form>
                <?php else: ?>
                  <span class="muted">—</span>
                <?php endif; ?>
              </td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>

    <?php
    $pagination = $rosterPagination;
    $paginationBasePath = $actionBase;
    $paginationQuery = $attBaseQuery;
    unset($paginationQuery['roster_page']);
    $paginationPageParam = 'roster_page';
    $paginationAriaLabel = 'Today unit attendance status pagination';
    require APP_ROOT . '/app/Views/partials/pagination.php';
    ?>

    <?php foreach ($rosterPageRows as $empRow):
      $attId = (int)($empRow['attendance_id'] ?? 0);
      if ($attId <= 0 || !empty($empRow['check_out_time'])) {
          continue;
      }
      $empFullName = trim((string)$empRow['first_name'] . ' ' . (string)$empRow['last_name']);
    ?>
      <dialog id="early-checkout-modal-<?= $attId ?>" class="modal" aria-labelledby="early-co-title-<?= $attId ?>">
        <div class="modal-head">
          <h3 id="early-co-title-<?= $attId ?>">Early Check-Out</h3>
          <button type="button" class="btn ghost btn-sm" data-modal-close aria-label="Close dialog">&times;</button>
        </div>
        <div class="modal-body">
          <p class="caption muted" style="margin: 0 0 0.85rem;">
            Check out <strong><?= e($empFullName) ?></strong> early. This will immediately end their active shift and block operational actions for the rest of today.
          </p>
          <form method="post" action="<?= e($actionBase . '/' . $attId . '/early-checkout') ?>" style="margin: 0;">
            <?= \App\Core\CSRF::field() ?>
            <div class="field" style="margin-bottom: 1rem;">
              <label for="early-co-reason-<?= $attId ?>" class="caption" style="display: block; margin-bottom: 0.25rem;">Reason (Optional)</label>
              <input type="text" id="early-co-reason-<?= $attId ?>" name="check_out_reason" maxlength="255" placeholder="e.g., Half-day, Emergency">
            </div>
            <div class="row" style="gap: 0.5rem; justify-content: flex-end;">
              <button type="button" class="btn ghost btn-sm" data-modal-close>Cancel</button>
              <button type="submit" class="btn danger btn-sm">Confirm Early Check-Out</button>
            </div>
          </form>
        </div>
      </dialog>
    <?php endforeach; ?>
  <?php endif; ?>
</section>

<?php if (!empty($stalePending)): ?>
  <section class="card" style="margin-bottom: 1.5rem;">
    <h2 style="margin: 0 0 0.25rem 0; font-size: 1.05rem;">Expired Unapproved Requests from Previous Business Days (<?= count($stalePending) ?>)</h2>
    <div class="table-wrap">
      <table>
        <thead>
          <tr>
            <th>Business Date</th>
            <th>Employee</th>
            <th>Position</th>
            <th>Requested</th>
            <th>Status</th>
          </tr>
        </thead>
        <tbody>
          <?php foreach ($stalePageRows as $sp): ?>
            <tr>
              <td><strong><?= e((string)$sp['attendance_date']) ?></strong></td>
              <td><?= e((string)$sp['first_name'] . ' ' . (string)$sp['last_name']) ?></td>
              <td><?= e((string)($sp['display_position'] ?? $sp['position'])) ?></td>
              <td class="caption muted tabular"><?= e($formatAttDt((string)$sp['requested_at'])) ?></td>
              <td><span class="status neutral">Pending (Expired)</span></td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
    <?php
    $pagination = $stalePagination;
    $paginationBasePath = $actionBase;
    $paginationQuery = $attBaseQuery;
    unset($paginationQuery['stale_page']);
    $paginationPageParam = 'stale_page';
    $paginationAriaLabel = 'Expired unapproved requests pagination';
    require APP_ROOT . '/app/Views/partials/pagination.php';
    ?>
  </section>
<?php endif; ?>

<!-- Recent Decisions History -->
<section class="card">
  <h2 style="margin: 0 0 0.25rem 0; font-size: 1.1rem;">Recent Attendance Request Decisions</h2>
  <?php if (empty($decisionsPageRows)): ?>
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
            <th>Decided</th>
            <th>Note</th>
          </tr>
        </thead>
        <tbody>
          <?php foreach ($decisionsPageRows as $dec): ?>
            <?php $dSt = (string)$dec['request_status']; ?>
            <tr>
              <td><strong><?= e((string)$dec['attendance_date']) ?></strong></td>
              <td>
                <?= e((string)$dec['first_name'] . ' ' . (string)$dec['last_name']) ?>
                <?php if ((string)($dec['employee_status'] ?? 'active') !== 'active'): ?>
                  <span class="caption muted">(Inactive)</span>
                <?php endif; ?>
                <?php if (!empty($dec['attributed_role'])): ?>
                  <div class="caption muted"><?= e((string)$dec['attributed_role']) ?></div>
                <?php endif; ?>
              </td>
              <td><span class="status <?= $dSt === 'approved' ? 'ok' : 'err' ?>"><?= e(ucfirst($dSt)) ?></span></td>
              <td class="caption">
                <?= e((string)($dec['decided_by_name'] ?? 'Business Manager')) ?>
                <?php if (!empty($dec['decided_by_status']) && (string)$dec['decided_by_status'] !== 'active'): ?>
                  <span class="muted">(Inactive)</span>
                <?php endif; ?>
              </td>
              <td class="caption muted tabular"><?= e($formatAttDt($dec['decided_at'] ?? null)) ?></td>
              <td class="caption"><?= e((string)($dec['decision_note'] ?: '—')) ?></td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
    <?php
    $pagination = $decisionsPagination;
    $paginationBasePath = $actionBase;
    $paginationQuery = $attBaseQuery;
    unset($paginationQuery['decisions_page']);
    $paginationPageParam = 'decisions_page';
    $paginationAriaLabel = 'Recent attendance decisions pagination';
    require APP_ROOT . '/app/Views/partials/pagination.php';
    ?>
  <?php endif; ?>
</section>
