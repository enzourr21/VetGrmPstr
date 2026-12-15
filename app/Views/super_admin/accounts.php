<?php require __DIR__ . '/_nav.php'; ?>

<div class="page-header">
  <div>
    <h1>Accounts</h1>
  </div>
  <div class="row">
    <button type="button" class="btn" data-modal-open="sa-new-account-modal">New account</button>
  </div>
</div>

<form method="get"
      action="/system-admin/accounts"
      class="card sa-filter-bar"
      data-async-form
      data-async-target="sa-accounts-list">
  <div class="sa-filter-grid">
    <div class="field sa-filter-field">
      <label for="sa_filter_type">Account Type</label>
      <select id="sa_filter_type" name="type" data-default-value="">
        <option value="" <?= $filterType === '' ? 'selected' : '' ?>>All Types</option>
        <option value="employee" <?= $filterType === 'employee' ? 'selected' : '' ?>>Employees</option>
        <option value="delivery" <?= $filterType === 'delivery' ? 'selected' : '' ?>>Delivery Personnel</option>
        <option value="customer" <?= $filterType === 'customer' ? 'selected' : '' ?>>Customers</option>
      </select>
    </div>

    <div class="field sa-filter-field">
      <label for="sa_filter_unit">Business Unit</label>
      <select id="sa_filter_unit" name="unit" data-default-value="">
        <option value="" <?= $filterUnit === null ? 'selected' : '' ?>>All Business Units</option>
        <?php foreach ($units as $u): ?>
          <option value="<?= (int)$u['business_unit_id'] ?>" <?= $filterUnit === (int)$u['business_unit_id'] ? 'selected' : '' ?>>
            <?= e((string)$u['business_unit_name']) ?>
          </option>
        <?php endforeach; ?>
      </select>
    </div>

    <div class="field sa-filter-field">
      <label for="sa_filter_status">Status</label>
      <select id="sa_filter_status" name="status" data-default-value="">
        <option value="" <?= $filterStatus === '' ? 'selected' : '' ?>>All Statuses</option>
        <option value="active" <?= $filterStatus === 'active' ? 'selected' : '' ?>>Active</option>
        <option value="inactive" <?= $filterStatus === 'inactive' ? 'selected' : '' ?>>Inactive</option>
      </select>
    </div>

    <div class="field sa-filter-field sa-filter-search">
      <label for="sa_filter_q">Search</label>
      <div class="async-suggest-wrap">
        <input id="sa_filter_q"
               name="q"
               type="search"
               role="combobox"
               aria-autocomplete="list"
               aria-expanded="false"
               autocomplete="off"
               placeholder="Name, email, or username..."
               value="<?= e($filterQuery) ?>"
               data-default-value=""
               data-async-suggest-url="/system-admin/accounts/suggestions">
      </div>
    </div>
  </div>
</form>

<section style="margin-top: 1.25rem;" data-async-region="sa-accounts-list">
  <?php require __DIR__ . '/_accounts_table.php'; ?>
</section>

<?php require __DIR__ . '/_new_account_modal.php'; ?>
