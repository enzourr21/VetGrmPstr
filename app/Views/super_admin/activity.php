<?php require __DIR__ . '/_nav.php'; ?>

<div class="page-header">
  <div>
    <h1>System Activity</h1>
  </div>
</div>

<form method="get"
      action="/system-admin/activity"
      class="card sa-filter-bar"
      data-async-form
      data-async-target="sa-activity-list">
  <div class="sa-filter-grid sa-filter-grid-3">
    <div class="field sa-filter-field">
      <label for="sa_act_unit">Business Unit</label>
      <select id="sa_act_unit" name="unit" data-default-value="">
        <option value="" <?= $filterUnit === null ? 'selected' : '' ?>>All Units &amp; System-Wide</option>
        <option value="system" <?= $filterUnit === 'system' ? 'selected' : '' ?>>System-Wide Only</option>
        <?php foreach ($units as $u): ?>
          <option value="<?= (int)$u['business_unit_id'] ?>" <?= $filterUnit === (int)$u['business_unit_id'] ? 'selected' : '' ?>>
            <?= e((string)$u['business_unit_name']) ?>
          </option>
        <?php endforeach; ?>
      </select>
    </div>

    <div class="field sa-filter-field">
      <label for="sa_act_action">Category</label>
      <select id="sa_act_action" name="action" data-default-value="">
        <option value="" <?= $filterAction === '' ? 'selected' : '' ?>>All Actions</option>
        <option value="account." <?= $filterAction === 'account.' ? 'selected' : '' ?>>Account Status</option>
        <option value="employee." <?= $filterAction === 'employee.' ? 'selected' : '' ?>>Employees</option>
        <option value="customer." <?= $filterAction === 'customer.' ? 'selected' : '' ?>>Customers</option>
        <option value="delivery_personnel." <?= $filterAction === 'delivery_personnel.' ? 'selected' : '' ?>>Delivery Personnel</option>
        <option value="business_unit." <?= $filterAction === 'business_unit.' ? 'selected' : '' ?>>Business Units</option>
        <option value="auth." <?= $filterAction === 'auth.' ? 'selected' : '' ?>>Authentication</option>
        <option value="role." <?= $filterAction === 'role.' ? 'selected' : '' ?>>Roles</option>
        <option value="order." <?= $filterAction === 'order.' ? 'selected' : '' ?>>Orders</option>
        <option value="appointment." <?= $filterAction === 'appointment.' ? 'selected' : '' ?>>Appointments</option>
      </select>
    </div>

    <div class="field sa-filter-field sa-filter-search">
      <label for="sa_act_q">Search</label>
      <div class="async-suggest-wrap">
        <input id="sa_act_q"
               name="q"
               type="search"
               role="combobox"
               aria-autocomplete="list"
               aria-expanded="false"
               autocomplete="off"
               placeholder="Summary, action code, or actor..."
               value="<?= e($filterQuery) ?>"
               data-default-value=""
               data-async-suggest-url="/system-admin/activity/suggestions">
      </div>
    </div>
  </div>
</form>

<section style="margin-top: 1.25rem;" data-async-region="sa-activity-list">
  <?php require __DIR__ . '/_activity_table.php'; ?>
</section>
