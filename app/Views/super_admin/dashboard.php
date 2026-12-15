<?php require __DIR__ . '/_nav.php'; ?>

<div class="page-header">
  <div>
    <h1>System Administrator Dashboard</h1>
  </div>
  <div class="row">
    <button type="button" class="btn" data-modal-open="sa-new-account-modal">New account</button>
  </div>
</div>

<!-- System-Wide Metric Cards -->
<div class="grid-3" style="margin-bottom: 1.5rem;">
  <article class="card stat-card">
    <span class="caption">Registered Customers</span>
    <p class="stat-value tabular"><?= (int)$stats['customers'] ?></p>
    <span class="caption">Active customer profiles</span>
  </article>
  <article class="card stat-card">
    <span class="caption">Active Employees</span>
    <p class="stat-value tabular"><?= (int)$stats['employees'] ?></p>
    <span class="caption">Across all three business units</span>
  </article>
  <article class="card stat-card">
    <span class="caption">System Administrators</span>
    <p class="stat-value tabular"><?= (int)$stats['sysadmins'] ?></p>
    <span class="caption">Global platform authority</span>
  </article>
  <article class="card stat-card">
    <span class="caption">Business Managers</span>
    <p class="stat-value tabular"><?= (int)$stats['managers'] ?></p>
    <span class="caption">Operational unit leadership</span>
  </article>
  <article class="card stat-card">
    <span class="caption">Total Appointments</span>
    <p class="stat-value tabular"><?= (int)$stats['appointments'] ?></p>
    <span class="caption">Veterinary &amp; Grooming bookings</span>
  </article>
  <article class="card stat-card">
    <span class="caption">Customer Orders &amp; Sales</span>
    <p class="stat-value tabular"><?= (int)($stats['orders'] + $stats['sales']) ?></p>
    <span class="caption">Order volume: <strong class="tabular"><?= money($stats['revenue']) ?></strong></span>
  </article>
</div>

<!-- Three Business Units Overview -->
<section style="margin-top: 2.25rem;">
  <div class="section-header" style="margin-top: 0;">
    <div>
      <h2>Business Units Overview</h2>
    </div>
    <a class="action-link" href="/system-admin/business-units">Detailed unit breakdown <span class="arrow" aria-hidden="true">&rarr;</span></a>
  </div>

  <div class="grid-3">
    <?php foreach ($units as $u):
      $uid = (int)$u['business_unit_id'];
    ?>
      <article class="card overview-card">
        <div>
          <div class="row" style="justify-content: space-between; margin-bottom: 0.5rem;">
            <span class="meta-label"><?= e($u['business_unit_name']) ?></span>
            <span class="status <?= $u['business_unit_status'] === 'active' ? 'ok' : 'warn' ?>"><?= e(ucfirst($u['business_unit_status'])) ?></span>
          </div>
          <h3><?= e($u['business_unit_name']) ?></h3>
          <dl class="meta-list">
            <div><dt>Business Manager</dt><dd><?= e($u['manager_names'] ?: 'None assigned') ?></dd></div>
            <div><dt>Active Staff</dt><dd class="tabular"><?= (int)$u['employee_count'] ?> employees</dd></div>
            <div><dt>Active Products</dt><dd class="tabular"><?= (int)$u['product_count'] ?> listed</dd></div>
            <div><dt>Appointments / Orders</dt><dd class="tabular"><?= (int)$u['appointment_count'] ?> appts &middot; <?= (int)$u['order_count'] ?> orders</dd></div>
          </dl>
        </div>
        <div class="overview-card-footer">
          <a class="action-link" href="/system-admin/accounts?type=employee&amp;unit=<?= $uid ?>">View Staff <span class="arrow" aria-hidden="true">&rarr;</span></a>
          <a class="action-link" href="/manager/units/<?= $uid ?>">Manager <span class="arrow" aria-hidden="true">&rarr;</span></a>
        </div>
      </article>
    <?php endforeach; ?>
  </div>
</section>

<!-- Pending Rider Applications -->
<?php $pendingRiders = is_array($pendingRiderApplications ?? null) ? $pendingRiderApplications : []; ?>
<section id="pending-rider-applications" style="margin-top: 2.5rem;">
  <div class="section-header" style="margin-top: 0;">
    <div>
      <h2>Pending Rider Applications</h2>
    </div>
    <span class="status <?= count($pendingRiders) > 0 ? 'warn' : 'ok' ?>"><?= count($pendingRiders) ?> Pending</span>
  </div>

  <div class="card">
    <?php if (empty($pendingRiders)): ?>
      <p class="muted" style="margin: 0;">No pending Delivery Personnel applications awaiting review.</p>
    <?php else: ?>
      <div class="table-wrap">
        <table>
          <thead>
            <tr>
              <th>Applicant</th>
              <th>Phone Number</th>
              <th>Plate No.</th>
              <th>Submitted</th>
              <th>Driver's License</th>
              <th>Actions</th>
            </tr>
          </thead>
          <tbody>
            <?php foreach ($pendingRiders as $app):
              $appId = (int)$app['application_id'];
              $appFirst = trim((string)($app['first_name'] ?? ''));
              $appMiddle = trim((string)($app['middle_name'] ?? ''));
              $appLast = trim((string)($app['last_name'] ?? ''));
              $appFullName = trim($appFirst . ($appMiddle !== '' ? ' ' . $appMiddle : '') . ($appLast !== '' ? ' ' . $appLast : ''));
              if ($appFullName === '') {
                  $appFullName = (string)($app['email'] ?? 'Applicant');
              }
              $appPhone = trim((string)($app['phone_number'] ?? ''));
              $appPlate = trim((string)($app['plate_number'] ?? ''));
              $appSubmitted = (string)($app['created_at'] ?? '');
              $hasLicenseImg = trim((string)($app['license_image_path'] ?? '')) !== '';
              $licenseUrl = '/system-admin/rider-applications/' . $appId . '/license';
            ?>
              <tr>
                <td>
                  <strong><?= e($appFullName) ?></strong>
                  <div class="caption muted"><?= e((string)($app['email'] ?? '')) ?></div>
                </td>
                <td><?= $appPhone !== '' ? e($appPhone) : '<span class="caption muted">—</span>' ?></td>
                <td>
                  <?php if ($appPlate !== ''): ?>
                    <code><?= e($appPlate) ?></code>
                  <?php else: ?>
                    <span class="caption muted">—</span>
                  <?php endif; ?>
                </td>
                <td class="tabular caption" style="white-space: nowrap;"><?= e($appSubmitted) ?></td>
                <td>
                  <?php if ($hasLicenseImg): ?>
                    <button type="button"
                            class="btn secondary btn-sm"
                            data-modal-open="sa-license-viewer-modal"
                            data-sa-view-license
                            data-license-url="<?= e($licenseUrl) ?>"
                            data-applicant-name="<?= e($appFullName) ?>"
                            data-plate-number="<?= e($appPlate !== '' ? $appPlate : '—') ?>"
                            data-phone-number="<?= e($appPhone !== '' ? $appPhone : '—') ?>"
                            data-submitted-at="<?= e($appSubmitted) ?>">
                      View License
                    </button>
                  <?php else: ?>
                    <span class="caption muted">No photo</span>
                  <?php endif; ?>
                </td>
                <td>
                  <div class="row" style="gap: 0.45rem; flex-wrap: nowrap;">
                    <form method="post" action="/system-admin/rider-applications/<?= $appId ?>/approve" style="margin:0;">
                      <?= \App\Core\CSRF::field() ?>
                      <button type="submit" class="btn btn-sm">Approve</button>
                    </form>
                    <form method="post" action="/system-admin/rider-applications/<?= $appId ?>/reject" style="margin:0;">
                      <?= \App\Core\CSRF::field() ?>
                      <button type="submit" class="btn danger btn-sm">Reject</button>
                    </form>
                  </div>
                </td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    <?php endif; ?>
  </div>
</section>

<!-- Active Delivery Personnel -->
<?php $activeRiders = is_array($activeDeliveryPersonnel ?? null) ? $activeDeliveryPersonnel : []; ?>
<section id="delivery-fleet" style="margin-top: 2.5rem;">
  <div class="section-header" style="margin-top: 0;">
    <div>
      <h2>Active Delivery Personnel</h2>
    </div>
    <span class="status ok"><?= count($activeRiders) ?> Active Riders</span>
  </div>

  <div class="card">
    <?php if (empty($activeRiders)): ?>
      <p class="muted" style="margin: 0;">No active Delivery Personnel accounts found.</p>
    <?php else: ?>
      <div class="table-wrap">
        <table>
          <thead>
            <tr>
              <th>Employee ID</th>
              <th>Rider Name</th>
              <th>Email / Phone</th>
              <th>Vehicle / Plate</th>
              <th>Status</th>
            </tr>
          </thead>
          <tbody>
            <?php foreach ($activeRiders as $rider):
              $empCode = 'EMP-' . str_pad((string)$rider['employee_id'], 4, '0', STR_PAD_LEFT);
              $rName = trim((string)$rider['first_name'] . ' ' . (string)$rider['last_name']);
            ?>
              <tr>
                <td><code><?= e($empCode) ?></code></td>
                <td><strong><?= e($rName) ?></strong></td>
                <td>
                  <div><?= e((string)$rider['email']) ?></div>
                  <?php if (!empty($rider['phone'])): ?>
                    <div class="caption muted"><?= e((string)$rider['phone']) ?></div>
                  <?php endif; ?>
                </td>
                <td>
                  <?php if (!empty($rider['vehicle_type']) && !empty($rider['plate_number'])): ?>
                    <?= e((string)$rider['vehicle_type']) ?> &middot; <code><?= e((string)$rider['plate_number']) ?></code>
                  <?php elseif (!empty($rider['plate_number'])): ?>
                    <code><?= e((string)$rider['plate_number']) ?></code>
                  <?php elseif (!empty($rider['vehicle_type'])): ?>
                    <?= e((string)$rider['vehicle_type']) ?>
                  <?php else: ?>
                    <span class="caption muted">Staff-Assigned</span>
                  <?php endif; ?>
                </td>
                <td><span class="status ok">Active</span></td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    <?php endif; ?>
  </div>
</section>

<!-- Recent System Activity -->
<section style="margin-top: 2.5rem;">
  <div class="section-header" style="margin-top: 0;">
    <div>
      <h2>Recent System Activity</h2>
    </div>
    <a class="action-link" href="/system-admin/activity">View full audit log <span class="arrow" aria-hidden="true">&rarr;</span></a>
  </div>

  <?php if (!$recentActivity): ?>
    <div class="card"><p class="muted">No administrative activity has been recorded yet.</p></div>
  <?php else: ?>
    <div class="table-wrap">
      <table>
        <thead>
          <tr>
            <th>Timestamp</th>
            <th>Action</th>
            <th>Business Unit</th>
            <th>Actor</th>
            <th>Summary</th>
          </tr>
        </thead>
        <tbody>
          <?php foreach ($recentActivity as $log): ?>
            <tr>
              <td class="tabular caption" style="white-space: nowrap;"><?= e($log['created_at']) ?></td>
              <td><code><?= e($log['action_code']) ?></code></td>
              <td><?= e($log['business_unit_name'] ?: 'System-Wide') ?></td>
              <td><?= e(trim((string)$log['actor_name']) !== '' ? $log['actor_name'] : ($log['actor_email'] ?: 'System')) ?></td>
              <td><?= e($log['summary']) ?></td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  <?php endif; ?>
</section>

<?php require __DIR__ . '/_new_account_modal.php'; ?>

<dialog class="modal sa-license-modal" id="sa-license-viewer-modal" aria-labelledby="sa-license-viewer-title">
  <div class="modal-head">
    <h3 id="sa-license-viewer-title">Driver's License Verification</h3>
    <button type="button" class="btn ghost btn-sm" data-modal-close aria-label="Close dialog">&times;</button>
  </div>
  <div class="modal-body">
    <div class="sa-license-meta">
      <div><strong>Applicant:</strong> <span data-sa-license-applicant>—</span></div>
      <div><strong>Phone:</strong> <span data-sa-license-phone>—</span></div>
      <div><strong>Plate No.:</strong> <code data-sa-license-plate>—</code></div>
      <div><strong>Submitted:</strong> <span class="tabular" data-sa-license-date>—</span></div>
    </div>
    <div class="sa-license-img-wrap">
      <img alt="Captured Professional Driver's License" data-sa-license-img>
    </div>
  </div>
</dialog>
