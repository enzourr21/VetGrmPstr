<?php require __DIR__ . '/_nav.php'; ?>

<div class="page-header">
  <div>
    <h1>Business Units</h1>
  </div>
</div>

<div class="grid-3" style="margin-bottom: 2.25rem;">
  <?php foreach ($units as $u):
    $uid = (int)$u['business_unit_id'];
    $isActive = ((string)$u['business_unit_status'] === 'active');
    $nextStatus = $isActive ? 'inactive' : 'active';
    $toggleLabel = $isActive ? 'Deactivate Unit' : 'Reactivate Unit';
  ?>
    <article class="card overview-card">
      <div>
        <div class="row" style="justify-content: space-between; margin-bottom: 0.65rem;">
          <span class="meta-label">Unit #<?= $uid ?></span>
          <span class="status <?= $isActive ? 'ok' : 'warn' ?>"><?= $isActive ? 'ACTIVE' : 'INACTIVE' ?></span>
        </div>
        <h2><?= e((string)$u['business_unit_name']) ?></h2>
        <dl class="meta-list">
          <div><dt>Operational Status</dt><dd><?= $isActive ? 'Active' : 'Inactive' ?></dd></div>
          <div><dt>Active Branches</dt><dd class="tabular"><?= (int)$u['branch_count'] ?></dd></div>
          <div><dt>Business Manager</dt><dd><?= e((string)($u['manager_names'] ?: 'Unassigned')) ?></dd></div>
          <div><dt>Assigned Employees</dt><dd class="tabular"><?= (int)$u['employee_count'] ?></dd></div>
          <div><dt>Catalog Products</dt><dd class="tabular"><?= (int)$u['product_count'] ?></dd></div>
          <div><dt>Appointments</dt><dd class="tabular"><?= (int)$u['appointment_count'] ?></dd></div>
          <div><dt>Customer Orders</dt><dd class="tabular"><?= (int)$u['order_count'] ?> (<?= money($u['order_revenue']) ?>)</dd></div>
        </dl>
      </div>
      <div class="overview-card-footer sa-unit-card-footer">
        <a class="btn secondary btn-sm" href="/system-admin/accounts?type=employee&amp;unit=<?= $uid ?>">View Unit Staff</a>
        <form method="post"
              action="/system-admin/business-units/<?= $uid ?>/status"
              class="inline"
              data-confirm-action="<?= e($toggleLabel . ' "' . (string)$u['business_unit_name'] . '"?') ?>">
          <?= \App\Core\CSRF::field() ?>
          <input type="hidden" name="business_unit_status" value="<?= e($nextStatus) ?>">
          <button type="submit" class="btn <?= $isActive ? 'ghost' : 'primary' ?> btn-sm">
            <?= e($toggleLabel) ?>
          </button>
        </form>
      </div>
    </article>
  <?php endforeach; ?>
</div>

<section>
  <div class="section-header" style="margin-top: 0;">
    <div>
      <h2>Operating Branches</h2>
    </div>
  </div>
  <div class="table-wrap">
    <table>
      <thead>
        <tr>
          <th>ID</th>
          <th>Business Unit</th>
          <th>Branch Name</th>
          <th>City</th>
          <th>Phone</th>
          <th>Status</th>
        </tr>
      </thead>
      <tbody>
        <?php foreach ($branches as $b): ?>
          <tr>
            <td class="tabular">#<?= (int)$b['branch_id'] ?></td>
            <td><span class="meta-label"><?= e((string)$b['business_unit_name']) ?></span></td>
            <td><strong><?= e((string)$b['branch_name']) ?></strong></td>
            <td><?= e((string)($b['city'] ?: '—')) ?></td>
            <td class="tabular"><?= e((string)($b['phone'] ?: '—')) ?></td>
            <td><span class="status <?= $b['branch_status'] === 'active' ? 'ok' : 'warn' ?>"><?= e(ucfirst((string)$b['branch_status'])) ?></span></td>
          </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>
</section>
