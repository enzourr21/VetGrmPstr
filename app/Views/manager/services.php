<?php
require __DIR__ . '/_nav.php';

$actionBase = !empty($isSuper) && !empty($unitId) ? '/manager/units/' . (int)$unitId . '/services' : '/manager/services';
$unitQuery = !empty($isSuper) && !empty($unitId) ? '?unit_id=' . (int)$unitId : '';
$catFilter = $selectedCategory ?? '';
$statusFilter = $selectedStatus ?? '';
$hasActiveFilters = ($catFilter !== '' || $statusFilter !== '');
$errorModalId = (string)($errorModalId ?? '');
$openCreateOnLoad = !empty($errors) && ($errorModalId === '' || $errorModalId === 'create-service-modal');
$pagination = $pagination ?? \App\Core\Pagination::resolve(count($services ?? []), 1, 15);
$totalMatching = (int)($pagination['total'] ?? count($services ?? []));
?>

<div class="page-head" style="display: flex; justify-content: space-between; align-items: flex-start; gap: 1rem; flex-wrap: wrap;">
  <div>
    <p class="eyebrow"><?= e($unitName) ?> Catalog</p>
    <h1>Grooming Services</h1>
    <p class="muted">Active and configured grooming treatments, categories, pricing rates, and duration rules.</p>
  </div>
  <div>
    <button type="button" class="btn primary" data-modal-open="create-service-modal" id="btn-create-service" style="display: inline-flex; align-items: center; gap: 0.5rem; font-weight: 600;">
      <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
        <line x1="12" y1="5" x2="12" y2="19"></line>
        <line x1="5" y1="12" x2="19" y2="12"></line>
      </svg>
      Create Service
    </button>
  </div>
</div>

<!-- Services Offerings Table Card -->
<section class="card" style="margin-bottom: 1.5rem;">
  <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 1rem; flex-wrap: wrap; gap: 0.85rem;">
    <div>
      <h2 style="margin: 0; font-size: 1.15rem;">
        Service Catalog Offerings (<span data-async-stat="matching"><?= $totalMatching ?></span><?= $hasActiveFilters ? ' filtered' : '' ?>)
      </h2>
      <span class="caption">Base appointment duration is the combined sum of selected services. Unavailable services are excluded from customer bookings.</span>
    </div>

    <!-- Exactly Two Filter Controls: Service Type & Availability -->
    <form method="get"
          action="<?= e($actionBase) ?>"
          style="display: flex; gap: 0.75rem; align-items: center; margin: 0; flex-wrap: wrap;"
          id="services-filter-form"
          data-async-form
          data-async-target="manager-services-results">
      <?php if (!empty($isSuper) && !str_contains($actionBase, '/units/')): ?>
        <input type="hidden" name="unit_id" value="<?= (int)$unitId ?>">
      <?php endif; ?>

      <div style="display: inline-flex; align-items: center; gap: 0.35rem;">
        <label for="filter-service-type" style="font-size: 0.88rem; font-weight: 600; color: var(--ink); margin: 0; white-space: nowrap;">Service Type:</label>
        <select id="filter-service-type" name="category" data-default-value="" onchange="this.form.submit()" style="padding: 0.35rem 0.65rem; font-size: 0.88rem; border-radius: var(--radius-sm, 6px); border: 1px solid var(--line-strong); background: var(--surface); color: var(--ink);">
          <option value="" <?= $catFilter === '' ? 'selected' : '' ?>>All</option>
          <?php foreach ($categories as $cat): ?>
            <option value="<?= e($cat) ?>" <?= $catFilter === $cat ? 'selected' : '' ?>><?= e($cat) ?></option>
          <?php endforeach; ?>
        </select>
      </div>

      <div style="display: inline-flex; align-items: center; gap: 0.35rem;">
        <label for="filter-availability" style="font-size: 0.88rem; font-weight: 600; color: var(--ink); margin: 0; white-space: nowrap;">Availability:</label>
        <select id="filter-availability" name="status" data-default-value="" onchange="this.form.submit()" style="padding: 0.35rem 0.65rem; font-size: 0.88rem; border-radius: var(--radius-sm, 6px); border: 1px solid var(--line-strong); background: var(--surface); color: var(--ink);">
          <option value="" <?= $statusFilter === '' ? 'selected' : '' ?>>All</option>
          <option value="active" <?= $statusFilter === 'active' ? 'selected' : '' ?>>Available</option>
          <option value="inactive" <?= $statusFilter === 'inactive' ? 'selected' : '' ?>>Unavailable</option>
        </select>
      </div>

      <a href="<?= e($actionBase . $unitQuery) ?>"
         class="btn ghost btn-sm"
         <?= $hasActiveFilters ? 'id="btn-reset-filters"' : 'hidden' ?>
         data-async-reset
         data-async-target="manager-services-results"
         style="padding: 0.35rem 0.65rem; font-size: 0.85rem;"
         title="Reset all filters">Reset</a>
    </form>
  </div>

  <div id="manager-services-results" data-async-region="manager-services-results">
    <?php require __DIR__ . '/_grooming_services_results.php'; ?>
  </div>
</section>

<!-- Create Service Modal -->
<dialog class="modal" id="create-service-modal" style="max-width: 620px;" <?= $openCreateOnLoad ? 'data-open-on-load="true"' : '' ?>>
  <div class="modal-head">
    <h3 style="margin: 0;">Create Grooming Service</h3>
    <button type="button" class="btn ghost btn-sm" data-modal-close aria-label="Close dialog">&times;</button>
  </div>
  <form method="post"
        action="<?= e($actionBase) ?>"
        id="form-create-service"
        data-async-mutate
        data-async-target="manager-services-results"
        data-async-reset-on-success="1"
        data-async-pending="Creating...">
    <?= \App\Core\CSRF::field() ?>
    <div class="modal-body" style="display: flex; flex-direction: column; gap: 1rem;">
      <p class="caption muted" style="margin: 0;">
        Add a new grooming treatment to the catalog. Configure its category, base pricing, duration limit, and extra rates.
      </p>

      <div class="async-form-errors" data-async-form-errors role="alert" <?= $openCreateOnLoad ? '' : 'hidden' ?>>
        <?php if ($openCreateOnLoad): ?>
          <strong>Please correct the following:</strong>
          <ul style="margin: 0.25rem 0 0 1.25rem; padding: 0;">
            <?php foreach ($errors as $field => $err): ?>
              <li><?= e($err) ?></li>
            <?php endforeach; ?>
          </ul>
        <?php endif; ?>
      </div>

      <div class="field" style="margin: 0;">
        <label for="create-service-name" style="font-weight: 600;">Service Name <span style="color: #dc2626;">*</span></label>
        <input id="create-service-name" type="text" name="service_name" required maxlength="200"
               value="<?= e($old['service_name'] ?? '') ?>"
               placeholder="e.g. Deluxe Spa Hydrobath &amp; Scissoring" style="width: 100%;">
        <p class="async-field-error" data-field-error="service_name" hidden></p>
        <span class="caption muted">A clear, descriptive treatment name.</span>
      </div>

      <div class="field" style="margin: 0;">
        <label for="create-service-category" style="font-weight: 600;">Service Category <span style="color: #dc2626;">*</span></label>
        <select id="create-service-category" name="grooming_category" required style="width: 100%;">
          <option value="">Select a category...</option>
          <?php foreach ($categories as $cat): ?>
            <option value="<?= e($cat) ?>" <?= ($old['grooming_category'] ?? '') === $cat ? 'selected' : '' ?>>
              <?= e($cat) ?>
            </option>
          <?php endforeach; ?>
        </select>
        <p class="async-field-error" data-field-error="grooming_category" hidden></p>
        <span class="caption muted">Select one of the four established grooming categories.</span>
      </div>

      <div class="field" style="margin: 0;">
        <label for="create-service-description" style="font-weight: 600;">Description</label>
        <textarea id="create-service-description" name="description" rows="3" style="width: 100%; resize: vertical;"
                  placeholder="Outline what is included in this treatment..."><?= e($old['description'] ?? '') ?></textarea>
      </div>

      <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 1rem;">
        <div class="field" style="margin: 0;">
          <label for="create-base-price" style="font-weight: 600;">Base Price (₱) <span style="color: #dc2626;">*</span></label>
          <input id="create-base-price" type="number" name="base_price" required min="0" step="0.01"
                 value="<?= e($old['base_price'] ?? '0.00') ?>" style="width: 100%;">
          <p class="async-field-error" data-field-error="base_price" hidden></p>
          <span class="caption muted">Standard fee for the service.</span>
        </div>

        <div class="field" style="margin: 0;">
          <label for="create-max-duration" style="font-weight: 600;">Maximum Duration (mins) <span style="color: #dc2626;">*</span></label>
          <input id="create-max-duration" type="number" name="estimated_duration_minutes" required min="1" step="1"
                 value="<?= e($old['estimated_duration_minutes'] ?? '30') ?>" style="width: 100%;">
          <p class="async-field-error" data-field-error="estimated_duration_minutes" hidden></p>
          <span class="caption muted">Expected time ceiling in minutes.</span>
        </div>
      </div>

      <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 1rem;">
        <div class="field" style="margin: 0;">
          <label for="create-addl-duration-rate" style="font-weight: 600;">Additional-Duration Rate (₱) <span style="color: #dc2626;">*</span></label>
          <input id="create-addl-duration-rate" type="number" name="additional_duration_rate" required min="0" step="0.01"
                 value="<?= e($old['additional_duration_rate'] ?? '0.00') ?>" style="width: 100%;">
          <p class="async-field-error" data-field-error="additional_duration_rate" hidden></p>
          <span class="caption muted">Rate charged if full appointment overruns.</span>
        </div>

        <div class="field" style="margin: 0;">
          <label for="create-addl-employee-fee" style="font-weight: 600;">Additional-Employee Fee (₱) <span style="color: #dc2626;">*</span></label>
          <input id="create-addl-employee-fee" type="number" name="additional_employee_fee" required min="0" step="0.01"
                 value="<?= e($old['additional_employee_fee'] ?? '0.00') ?>" style="width: 100%;">
          <p class="async-field-error" data-field-error="additional_employee_fee" hidden></p>
          <span class="caption muted">Rate charged when an extra staff is assigned.</span>
        </div>
      </div>
    </div>
    <div class="modal-foot" style="display: flex; justify-content: flex-end; gap: 0.5rem; border-top: 1px solid var(--border, #e5e7eb); padding-top: 1rem; margin-top: 0.5rem;">
      <button type="button" class="btn ghost btn-sm" data-modal-close>Cancel</button>
      <button type="submit" class="btn primary btn-sm" id="btn-submit-create-service">Create Service</button>
    </div>
  </form>
</dialog>
