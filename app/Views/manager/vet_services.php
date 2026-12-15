<?php
require __DIR__ . '/_nav.php';

$actionBase = !empty($isSuper) && !empty($unitId) ? '/manager/units/' . (int)$unitId . '/services' : '/manager/services';
$unitQuery = !empty($isSuper) && !empty($unitId) ? '?unit_id=' . (int)$unitId : '';
$q = $searchQuery ?? '';
$statusFilter = $selectedStatus ?? '';
$hasActiveFilters = ($statusFilter !== '' || $q !== '');
$suggestEndpoint = str_contains($actionBase, '/units/')
    ? ($actionBase . '/suggestions')
    : ('/manager/services/suggestions' . (!empty($isSuper) ? ('?unit_id=' . (int)$unitId) : ''));
$errorModalId = (string)($errorModalId ?? '');
$openCreateOnLoad = !empty($errors) && ($errorModalId === '' || $errorModalId === 'create-service-modal');
$pagination = $pagination ?? \App\Core\Pagination::resolve(count($services ?? []), 1, 15);
$totalMatching = (int)($pagination['total'] ?? count($services ?? []));
?>

<div class="page-head" style="display: flex; justify-content: space-between; align-items: center; gap: 1rem; flex-wrap: wrap;">
  <div>
    <h1>Medical Services</h1>
  </div>
  <div>
    <button type="button" class="btn primary" data-modal-open="create-service-modal" id="btn-create-service" style="display: inline-flex; align-items: center; gap: 0.5rem; font-weight: 600;">
      <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
        <line x1="12" y1="5" x2="12" y2="19"></line>
        <line x1="5" y1="12" x2="19" y2="12"></line>
      </svg>
      Add Medical Service
    </button>
  </div>
</div>

<!-- Search & Filtering Bar (Consistent with Grooming Services, Employees, & Products) -->
<section class="card" style="margin-bottom: 1.25rem; padding: 1rem 1.25rem;">
  <form method="get"
        action="<?= e($actionBase) ?>"
        class="row"
        style="gap: 1rem; align-items: flex-end; flex-wrap: wrap;"
        id="services-filter-form"
        data-async-form
        data-async-target="manager-services-results">
    <?php if (!empty($isSuper) && !str_contains($actionBase, '/units/')): ?>
      <input type="hidden" name="unit_id" value="<?= (int)$unitId ?>">
    <?php endif; ?>

    <div class="field" style="margin: 0; min-width: 240px; flex: 1;">
      <label for="vet-service-search" class="caption" style="display: block; margin-bottom: 0.25rem;">Search Medical Service or Description</label>
      <div class="async-suggest-wrap">
        <div class="search-input-wrap">
          <svg class="search-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
            <circle cx="11" cy="11" r="8"></circle>
            <line x1="21" y1="21" x2="16.65" y2="16.65"></line>
          </svg>
          <input id="vet-service-search"
                 type="search"
                 name="q"
                 value="<?= e($q) ?>"
                 data-default-value=""
                 data-async-suggest-url="<?= e($suggestEndpoint) ?>"
                 autocomplete="off"
                 role="combobox"
                 aria-autocomplete="list"
                 aria-expanded="false"
                 placeholder="Search by service name or description..."
                 class="search-input">
        </div>
        <div class="async-suggest-list" role="listbox" hidden></div>
      </div>
    </div>

    <div class="field" style="margin: 0; width: 185px;">
      <label for="filter-availability" class="caption" style="display: block; margin-bottom: 0.25rem;">Availability</label>
      <select id="filter-availability" name="status" data-default-value="" style="width: 100%;">
        <option value="" <?= $statusFilter === '' ? 'selected' : '' ?> data-async-stat="total" data-async-stat-template="All ({value})">All (<?= (int)($statusCounts['total'] ?? 0) ?>)</option>
        <option value="active" <?= $statusFilter === 'active' ? 'selected' : '' ?> data-async-stat="active" data-async-stat-template="Available ({value})">Available (<?= (int)($statusCounts['active'] ?? 0) ?>)</option>
        <option value="inactive" <?= $statusFilter === 'inactive' ? 'selected' : '' ?> data-async-stat="inactive" data-async-stat-template="Unavailable ({value})">Unavailable (<?= (int)($statusCounts['inactive'] ?? 0) ?>)</option>
      </select>
    </div>
  </form>
</section>

<!-- Medical Services Offerings Table Card -->
<section class="card" style="margin-bottom: 1.5rem;">
  <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 1rem; flex-wrap: wrap; gap: 0.85rem;">
    <h2 style="margin: 0; font-size: 1.15rem;">
      Medical Services (<span data-async-stat="matching"><?= $totalMatching ?></span><?= $hasActiveFilters ? ' filtered' : '' ?>)
    </h2>
  </div>

  <div id="manager-services-results" data-async-region="manager-services-results">
    <?php require __DIR__ . '/_vet_services_results.php'; ?>
  </div>
</section>

<!-- Native <dialog> Modal: Create Medical Service -->
<dialog class="modal" id="create-service-modal" style="max-width: 520px;" aria-labelledby="create-service-modal-title" <?= $openCreateOnLoad ? 'data-open-on-load="true"' : '' ?>>
  <div class="modal-head">
    <div>
      <p class="caption muted" style="margin: 0;">Veterinary Clinic Catalog</p>
      <h3 id="create-service-modal-title" style="margin: 0.15rem 0 0 0;">Add Medical Service</h3>
    </div>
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
      <div class="async-form-errors" data-async-form-errors role="alert" <?= $openCreateOnLoad ? '' : 'hidden' ?>>
        <?php if ($openCreateOnLoad): ?>
          <?= e((string)reset($errors)) ?>
        <?php endif; ?>
      </div>

      <div class="field" style="margin: 0;">
        <label for="create-service-name" style="font-weight: 600; font-size: 0.88rem; display: block; margin-bottom: 0.35rem;">Service Name *</label>
        <input type="text" id="create-service-name" name="service_name" required maxlength="200"
               value="<?= e($old['service_name'] ?? '') ?>"
               placeholder="e.g. Feline Viral Rhinotracheitis Vaccination"
               style="width: 100%; height: 38px;">
        <p class="async-field-error" data-field-error="service_name" <?= !empty($errors['service_name']) ? '' : 'hidden' ?>><?= e($errors['service_name'] ?? '') ?></p>
      </div>

      <div class="field" style="margin: 0;">
        <label for="create-base-price" style="font-weight: 600; font-size: 0.88rem; display: block; margin-bottom: 0.35rem;">Base Price (₱) *</label>
        <input type="number" id="create-base-price" name="base_price" required min="0" step="0.01"
               value="<?= e($old['base_price'] ?? '') ?>"
               placeholder="0.00"
               style="width: 100%; height: 38px;">
        <p class="async-field-error" data-field-error="base_price" <?= !empty($errors['base_price']) ? '' : 'hidden' ?>><?= e($errors['base_price'] ?? '') ?></p>
      </div>

      <div class="field" style="margin: 0;">
        <label for="create-description" style="font-weight: 600; font-size: 0.88rem; display: block; margin-bottom: 0.35rem;">Clinical Description</label>
        <textarea id="create-description" name="description" rows="3"
                  placeholder="Clinical purpose, indications, protocol, or pre-requisite diagnostic instructions..."
                  style="width: 100%; padding: 0.5rem; font-family: inherit; font-size: 0.88rem; border-radius: var(--radius-sm, 6px); border: 1px solid var(--line-strong); background: var(--surface); color: var(--ink);"><?= e($old['description'] ?? '') ?></textarea>
      </div>
    </div>

    <div class="modal-foot" style="display: flex; justify-content: flex-end; gap: 0.5rem;">
      <button type="button" class="btn ghost btn-sm" data-modal-close>Cancel</button>
      <button type="submit" class="btn primary btn-sm">Create Medical Service</button>
    </div>
  </form>
</dialog>

<script>
(function () {
  function isFormDirty(form) {
    var els = form.elements;
    for (var i = 0; i < els.length; i++) {
      var el = els[i];
      if (!el.name || el.type === 'hidden' || el.type === 'submit' || el.type === 'button') continue;
      if (el.tagName === 'SELECT') {
        for (var j = 0; j < el.options.length; j++) {
          if (el.options[j].selected !== el.options[j].defaultSelected) return true;
        }
      } else if (el.type === 'checkbox' || el.type === 'radio') {
        if (el.checked !== el.defaultChecked) return true;
      } else {
        if (el.value !== el.defaultValue) return true;
      }
    }
    return false;
  }

  function resetConfirmState(form) {
    form.dataset.snapshotConfirmed = '0';
    var notice = form.querySelector('[data-snapshot-confirm]');
    if (notice) notice.hidden = true;
    var btn = form.querySelector('[data-save-changes-btn]');
    if (btn) btn.textContent = 'Save Changes';
  }

  function syncFormState(form) {
    var dirty = isFormDirty(form);
    var btn = form.querySelector('[data-save-changes-btn]');
    if (btn) btn.disabled = !dirty;
    if (!dirty || form.dataset.snapshotConfirmed === '1') {
      resetConfirmState(form);
    }
  }

  document.addEventListener('input', function (e) {
    var form = e.target && e.target.closest ? e.target.closest('form[data-service-edit-form]') : null;
    if (form) syncFormState(form);
  });

  document.addEventListener('change', function (e) {
    var form = e.target && e.target.closest ? e.target.closest('form[data-service-edit-form]') : null;
    if (form) syncFormState(form);
  });

  document.addEventListener('submit', function (e) {
    var form = e.target && e.target.matches && e.target.matches('form[data-service-edit-form]') ? e.target : null;
    if (!form) return;
    if (!isFormDirty(form)) {
      e.preventDefault();
      e.stopImmediatePropagation();
      return;
    }
    if (form.dataset.snapshotConfirmed !== '1') {
      e.preventDefault();
      e.stopImmediatePropagation();
      form.dataset.snapshotConfirmed = '1';
      var notice = form.querySelector('[data-snapshot-confirm]');
      if (notice) notice.hidden = false;
      var btn = form.querySelector('[data-save-changes-btn]');
      if (btn) btn.textContent = 'Confirm & Save';
    }
  }, true);

  document.addEventListener('click', function (e) {
    var closeBtn = e.target && e.target.closest ? e.target.closest('[data-modal-close]') : null;
    if (!closeBtn) return;
    var dlg = closeBtn.closest('dialog');
    var form = dlg ? dlg.querySelector('form[data-service-edit-form]') : null;
    if (form) {
      form.reset();
      resetConfirmState(form);
      var btn = form.querySelector('[data-save-changes-btn]');
      if (btn) btn.disabled = true;
    }
  });
})();
</script>
