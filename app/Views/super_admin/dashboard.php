<?php require __DIR__ . '/_nav.php'; ?>

<div class="page-header">
  <div>
    <span class="section-kicker">Executive Governance</span>
    <h1>System Administrator Dashboard</h1>
    <p class="muted">Real-time operational summary across Pet Store, Veterinary Clinic, and Grooming Services.</p>
  </div>
  <div class="row">
    <a href="/system-admin/administrators#create-sysadmin-form" class="btn secondary">New System Admin</a>
    <a href="/system-admin/employees#create-employee-form" class="btn">New Employee Account</a>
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
    <span class="caption"><a href="/system-admin/administrators">Manage global administrators &rarr;</a></span>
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
            <div><dt>Appointments / Orders</dt><dd class="tabular"><?= (int)$u['appointment_count'] ?> appts · <?= (int)$u['order_count'] ?> orders</dd></div>
          </dl>
        </div>
        <div class="overview-card-footer">
          <a class="action-link" href="/sysadmin/units/<?= $uid ?>">Unit Admin <span class="arrow" aria-hidden="true">&rarr;</span></a>
          <a class="action-link" href="/manager/units/<?= $uid ?>">Manager <span class="arrow" aria-hidden="true">&rarr;</span></a>
        </div>
      </article>
    <?php endforeach; ?>
  </div>
</section>

<!-- Delivery Fleet & Rider Applications -->
<?php
$pendingApps = is_array($pendingRiderApplications ?? null) ? $pendingRiderApplications : [];
$activeRiders = is_array($activeDeliveryPersonnel ?? null) ? $activeDeliveryPersonnel : [];
?>
<section id="delivery-fleet" style="margin-top: 2.5rem;">
  <div class="section-header" style="margin-top: 0;">
    <div>
      <h2>Delivery Fleet &amp; Rider Applications</h2>
      <p class="caption muted" style="margin: 0.2rem 0 0;">Review self-service rider applications and manage cross-unit Delivery Personnel.</p>
    </div>
    <span class="status <?= count($pendingApps) > 0 ? 'warn' : 'ok' ?>"><?= count($pendingApps) ?> Pending · <?= count($activeRiders) ?> Active Riders</span>
  </div>

  <!-- Pending Rider Applications -->
  <div class="card" style="margin-bottom: 1.25rem;">
    <h3 style="margin: 0 0 0.85rem; font-size: 1rem;">Pending Rider Applications</h3>
    <?php if (empty($pendingApps)): ?>
      <p class="muted" style="margin: 0;">No pending rider applications at this time.</p>
    <?php else: ?>
      <div class="table-wrap">
        <table>
          <thead>
            <tr>
              <th>Applicant</th>
              <th>License &amp; Vehicle</th>
              <th>Notes</th>
              <th>Submitted</th>
              <th style="text-align: right;">Actions</th>
            </tr>
          </thead>
          <tbody>
            <?php foreach ($pendingApps as $app):
              $appId = (int)$app['application_id'];
              $appName = trim((string)($app['first_name'] ?? '') . ' ' . (string)($app['last_name'] ?? ''));
            ?>
              <tr>
                <td>
                  <strong><?= e($appName !== '' ? $appName : 'User #' . (int)$app['user_id']) ?></strong>
                  <div class="caption muted"><?= e((string)($app['email'] ?? '')) ?></div>
                  <?php if (!empty($app['phone'])): ?>
                    <div class="caption muted"><?= e((string)$app['phone']) ?></div>
                  <?php endif; ?>
                </td>
                <td>
                  <div><strong><?= e((string)$app['vehicle_type']) ?></strong><?php if (!empty($app['plate_number'])): ?> &middot; <code><?= e((string)$app['plate_number']) ?></code><?php endif; ?></div>
                  <div class="caption muted">License: <code><?= e((string)$app['license_number']) ?></code></div>
                </td>
                <td class="caption"><?= !empty($app['notes']) ? e((string)$app['notes']) : '<span class="muted">—</span>' ?></td>
                <td class="tabular caption"><?= e((string)$app['created_at']) ?></td>
                <td style="text-align: right; white-space: nowrap;">
                  <div style="display: inline-flex; align-items: center; gap: 0.45rem; flex-wrap: wrap; justify-content: flex-end;">
                    <form method="post" action="/system-admin/rider-applications/<?= $appId ?>/approve" style="display: inline;">
                      <?= \App\Core\CSRF::field() ?>
                      <button type="submit" class="btn btn-sm primary">Approve</button>
                    </form>
                    <form method="post" action="/system-admin/rider-applications/<?= $appId ?>/reject" style="display: inline-flex; align-items: center; gap: 0.35rem;">
                      <?= \App\Core\CSRF::field() ?>
                      <input type="text" name="review_notes" placeholder="Optional reason…" aria-label="Rejection reason" style="width: 140px; padding: 0.3rem 0.5rem; font-size: 0.8rem;">
                      <button type="submit" class="btn btn-sm danger">Reject</button>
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

  <!-- Active Delivery Personnel -->
  <div class="card">
    <h3 style="margin: 0 0 0.85rem; font-size: 1rem;">Active Delivery Personnel</h3>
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
                  <?php if (!empty($rider['vehicle_type'])): ?>
                    <?= e((string)$rider['vehicle_type']) ?>
                    <?php if (!empty($rider['plate_number'])): ?>
                      &middot; <code><?= e((string)$rider['plate_number']) ?></code>
                    <?php endif; ?>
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
            <td class="tabular caption"><?= e($log['created_at']) ?></td>
            <td><code><?= e($log['action_code']) ?></code></td>
            <td><?= e($log['business_unit_name'] ?: 'System-Wide') ?></td>
            <td><?= e(trim((string)$log['actor_name']) !== '' ? $log['actor_name'] : ($log['actor_email'] ?: 'System')) ?></td>
            <td><?= e($log['summary']) ?></td>
          </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  <?php endif; ?>
</section>

