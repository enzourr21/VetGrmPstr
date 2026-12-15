<?php
$actionBase = !empty($isSuper) && !empty($unitId) ? '/manager/units/' . (int)$unitId . '/services' : '/manager/services';
$unitQuery = !empty($isSuper) && !empty($unitId) ? '?unit_id=' . (int)$unitId : '';
$catFilter = $selectedCategory ?? '';
$statusFilter = $selectedStatus ?? '';
$services = $services ?? [];
$categories = $categories ?? [];
$pagination = $pagination ?? \App\Core\Pagination::resolve(count($services), 1, 15);
$totalMatching = (int)($pagination['total'] ?? count($services));
$paginationBasePath = $paginationBasePath ?? $actionBase;
$paginationQuery = $paginationQuery ?? [];
$paginationAriaLabel = 'Grooming services pagination';
$errorModalId = (string)($errorModalId ?? '');
$errors = is_array($errors ?? null) ? $errors : [];
?>
<?php if (empty($services)): ?>
  <div class="empty" style="text-align: center; padding: 2.5rem 1rem;">
    <p style="margin: 0 0 0.5rem 0; font-size: 1.05rem; font-weight: 600;">No grooming services found</p>
    <p class="muted" style="margin: 0 0 1rem 0;">No services match the selected filter criteria.</p>
    <?php if ($catFilter !== '' || $statusFilter !== ''): ?>
      <a href="<?= e($actionBase . $unitQuery) ?>" class="btn secondary btn-sm" style="margin-right: 0.5rem;" data-async-link data-async-clear-form>Clear Filters</a>
    <?php endif; ?>
    <button type="button" class="btn primary btn-sm" data-modal-open="create-service-modal">+ Create New Service</button>
  </div>
<?php else: ?>
  <div class="table-wrap">
    <table class="grooming-services-table">
      <thead>
        <tr>
          <th style="min-width: 140px; text-align: left;">Service Name</th>
          <th style="width: 115px; text-align: left;">Category</th>
          <th style="width: 75px; text-align: right;">Base Price</th>
          <th style="width: 85px; text-align: right;">Max Duration</th>
          <th style="width: 95px; text-align: right;">Addl. Duration Rate</th>
          <th style="width: 95px; text-align: right;">Addl. Employee Fee</th>
          <th style="width: 85px; text-align: center;">Availability</th>
          <th style="width: 96px; text-align: right;">Actions</th>
        </tr>
      </thead>
      <tbody>
        <?php foreach ($services as $srv): ?>
          <?php
            $cat = $srv['grooming_category'] ?: 'Bathing & Brushing';
            $isAvail = ($srv['service_status'] === 'active');
          ?>
          <tr id="service-row-<?= (int)$srv['service_id'] ?>">
            <td>
              <strong style="display: block; font-size: 0.88rem; font-weight: 650; word-break: break-word; color: var(--ink);"><?= e($srv['service_name']) ?></strong>
            </td>
            <td>
              <span class="meta-label"><?= e($cat) ?></span>
            </td>
            <td class="tabular" style="text-align: right; font-weight: 700; color: var(--ink); white-space: nowrap; font-size: 0.85rem;">
              <?= peso((float)$srv['base_price']) ?>
            </td>
            <td class="tabular" style="text-align: right; white-space: nowrap; font-size: 0.85rem;">
              <strong><?= (int)$srv['estimated_duration_minutes'] ?></strong> <span class="caption muted" style="font-size: 0.75rem;">mins</span>
            </td>
            <td class="tabular" style="text-align: right; white-space: nowrap; font-size: 0.85rem;">
              <?= peso((float)$srv['additional_duration_rate']) ?>
            </td>
            <td class="tabular" style="text-align: right; white-space: nowrap; font-size: 0.85rem;">
              <?= peso((float)$srv['additional_employee_fee']) ?>
            </td>
            <td style="text-align: center; white-space: nowrap;">
              <?php if ($isAvail): ?>
                <span class="status ok">Available</span>
              <?php else: ?>
                <span class="status err">Unavailable</span>
              <?php endif; ?>
            </td>
            <td style="text-align: right; white-space: nowrap;">
              <div style="display: inline-flex; justify-content: flex-end; gap: 0.35rem; align-items: center;">
                <button type="button"
                        class="btn-icon-action"
                        data-modal-open="edit-service-modal-<?= (int)$srv['service_id'] ?>"
                        title="Edit <?= e($srv['service_name']) ?>"
                        aria-label="Edit <?= e($srv['service_name']) ?>">
                  <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                    <path d="M11 4H4a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2v-7"></path>
                    <path d="M18.5 2.5a2.121 2.121 0 0 1 3 3L12 15l-4 1 1-4 9.5-9.5z"></path>
                  </svg>
                </button>
                <?php if ($isAvail): ?>
                  <button type="button"
                          class="btn-icon-action is-danger"
                          data-modal-open="toggle-modal-<?= (int)$srv['service_id'] ?>"
                          title="Mark <?= e($srv['service_name']) ?> unavailable"
                          aria-label="Mark <?= e($srv['service_name']) ?> unavailable">
                    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                      <circle cx="12" cy="12" r="10"></circle>
                      <line x1="4.93" y1="4.93" x2="19.07" y2="19.07"></line>
                    </svg>
                  </button>
                <?php else: ?>
                  <button type="button"
                          class="btn-icon-action is-positive"
                          data-modal-open="toggle-modal-<?= (int)$srv['service_id'] ?>"
                          title="Mark <?= e($srv['service_name']) ?> available"
                          aria-label="Mark <?= e($srv['service_name']) ?> available">
                    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                      <path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"></path>
                      <polyline points="22 4 12 14.01 9 11.01"></polyline>
                    </svg>
                  </button>
                <?php endif; ?>
              </div>
            </td>
          </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>
<?php endif; ?>

<?php require APP_ROOT . '/app/Views/partials/pagination.php'; ?>

<!-- Edit Service Modals & Availability Confirmation Dialogs (Current Page Rows Only) -->
<?php foreach ($services as $srv): ?>
  <?php
    $srvId = (int)$srv['service_id'];
    $curCat = (string)($srv['grooming_category'] ?: 'Bathing & Brushing');
    $isAvail = ($srv['service_status'] === 'active');
    $isThisEditError = ($errorModalId === 'edit-service-modal-' . $srvId && !empty($errors));
  ?>

  <dialog class="modal" id="edit-service-modal-<?= $srvId ?>" style="max-width: 620px;" <?= $isThisEditError ? 'data-open-on-load="true"' : '' ?>>
    <div class="modal-head">
      <h3 style="margin: 0;">Edit Service: <?= e($srv['service_name']) ?></h3>
      <button type="button" class="btn ghost btn-sm" data-modal-close aria-label="Close dialog">&times;</button>
    </div>
    <form method="post"
          action="<?= e($actionBase) ?>/<?= $srvId ?>/update"
          id="form-edit-service-<?= $srvId ?>"
          data-service-edit-form
          data-async-mutate
          data-async-target="manager-services-results"
          data-async-pending="Saving...">
      <?= \App\Core\CSRF::field() ?>
      <div class="modal-body" style="display: flex; flex-direction: column; gap: 1rem;">
        <div class="async-form-errors" data-async-form-errors role="alert" <?= $isThisEditError ? '' : 'hidden' ?>>
          <?php if ($isThisEditError): ?>
            <?= e((string)reset($errors)) ?>
          <?php endif; ?>
        </div>

        <div class="field" style="margin: 0;">
          <label for="edit-name-<?= $srvId ?>" style="font-weight: 600;">Service Name <span style="color: #dc2626;">*</span></label>
          <input id="edit-name-<?= $srvId ?>" type="text" name="service_name" required maxlength="200"
                 value="<?= e($srv['service_name']) ?>" style="width: 100%;">
          <p class="async-field-error" data-field-error="service_name" hidden></p>
        </div>

        <div class="field" style="margin: 0;">
          <label for="edit-cat-<?= $srvId ?>" style="font-weight: 600;">Service Category <span style="color: #dc2626;">*</span></label>
          <select id="edit-cat-<?= $srvId ?>" name="grooming_category" required style="width: 100%;">
            <?php foreach ($categories as $cat): ?>
              <option value="<?= e($cat) ?>" <?= $curCat === $cat ? 'selected' : '' ?>>
                <?= e($cat) ?>
              </option>
            <?php endforeach; ?>
          </select>
          <p class="async-field-error" data-field-error="grooming_category" hidden></p>
        </div>

        <div class="field" style="margin: 0;">
          <label for="edit-desc-<?= $srvId ?>" style="font-weight: 600;">Description</label>
          <textarea id="edit-desc-<?= $srvId ?>" name="description" rows="3" style="width: 100%; resize: vertical;"><?= e($srv['description'] ?: '') ?></textarea>
        </div>

        <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 1rem;">
          <div class="field" style="margin: 0;">
            <label for="edit-price-<?= $srvId ?>" style="font-weight: 600;">Base Price (₱) <span style="color: #dc2626;">*</span></label>
            <input id="edit-price-<?= $srvId ?>" type="number" name="base_price" required min="0" step="0.01"
                   value="<?= number_format((float)$srv['base_price'], 2, '.', '') ?>" style="width: 100%;">
            <p class="async-field-error" data-field-error="base_price" hidden></p>
          </div>

          <div class="field" style="margin: 0;">
            <label for="edit-dur-<?= $srvId ?>" style="font-weight: 600;">Maximum Duration (mins) <span style="color: #dc2626;">*</span></label>
            <input id="edit-dur-<?= $srvId ?>" type="number" name="estimated_duration_minutes" required min="1" step="1"
                   value="<?= (int)$srv['estimated_duration_minutes'] ?>" style="width: 100%;">
            <p class="async-field-error" data-field-error="estimated_duration_minutes" hidden></p>
          </div>
        </div>

        <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 1rem;">
          <div class="field" style="margin: 0;">
            <label for="edit-rate-<?= $srvId ?>" style="font-weight: 600;">Additional-Duration Rate (₱) <span style="color: #dc2626;">*</span></label>
            <input id="edit-rate-<?= $srvId ?>" type="number" name="additional_duration_rate" required min="0" step="0.01"
                   value="<?= number_format((float)$srv['additional_duration_rate'], 2, '.', '') ?>" style="width: 100%;">
            <p class="async-field-error" data-field-error="additional_duration_rate" hidden></p>
          </div>

          <div class="field" style="margin: 0;">
            <label for="edit-fee-<?= $srvId ?>" style="font-weight: 600;">Additional-Employee Fee (₱) <span style="color: #dc2626;">*</span></label>
            <input id="edit-fee-<?= $srvId ?>" type="number" name="additional_employee_fee" required min="0" step="0.01"
                   value="<?= number_format((float)$srv['additional_employee_fee'], 2, '.', '') ?>" style="width: 100%;">
            <p class="async-field-error" data-field-error="additional_employee_fee" hidden></p>
          </div>
        </div>
        <div data-snapshot-confirm hidden style="background: #eff6ff; border-left: 3px solid #3b82f6; padding: 0.65rem 0.85rem; border-radius: 4px; font-size: 0.85rem; color: #1e40af;">
          Changes will apply to future bookings only. Existing confirmed appointments will retain their original pricing and duration snapshots. Click <strong>Confirm &amp; Save</strong> to apply.
        </div>
      </div>
      <div class="modal-foot" style="display: flex; justify-content: flex-end; gap: 0.5rem; border-top: 1px solid var(--border, #e5e7eb); padding-top: 1rem; margin-top: 0.5rem;">
        <button type="button" class="btn ghost btn-sm" data-modal-close>Cancel</button>
        <button type="submit" class="btn primary btn-sm" data-save-changes-btn disabled>Save Changes</button>
      </div>
    </form>
  </dialog>

  <dialog class="modal" id="toggle-modal-<?= $srvId ?>" style="max-width: 500px;">
    <div class="modal-head">
      <h3 style="margin: 0; color: <?= $isAvail ? '#991b1b' : '#065f46' ?>;">
        <?= $isAvail ? 'Mark Service as Unavailable' : 'Mark Service as Available' ?>
      </h3>
      <button type="button" class="btn ghost btn-sm" data-modal-close aria-label="Close dialog">&times;</button>
    </div>
    <form method="post"
          action="<?= e($actionBase) ?>/<?= $srvId ?>/status"
          id="form-toggle-status-<?= $srvId ?>"
          data-async-mutate
          data-async-target="manager-services-results"
          data-async-pending="Updating...">
      <?= \App\Core\CSRF::field() ?>
      <input type="hidden" name="status" value="<?= $isAvail ? 'inactive' : 'active' ?>">
      <div class="modal-body">
        <div class="async-form-errors" data-async-form-errors role="alert" hidden></div>
        <?php if ($isAvail): ?>
          <p style="margin: 0 0 1rem 0; font-size: 0.95rem;">
            Are you sure you want to mark <strong><?= e($srv['service_name']) ?></strong> as <strong>Unavailable</strong>?
          </p>
          <div style="background: #fef2f2; border: 1px solid #fecaca; border-radius: 6px; padding: 0.85rem; font-size: 0.85rem; color: #991b1b; line-height: 1.45;">
            <strong>Operational Impact:</strong>
            <ul style="margin: 0.35rem 0 0 1.2rem; padding: 0;">
              <li>Customers will no longer be able to select this service for new appointment bookings.</li>
              <li>Existing confirmed appointments and historical appointment records will remain completely intact.</li>
            </ul>
          </div>
        <?php else: ?>
          <p style="margin: 0 0 1rem 0; font-size: 0.95rem;">
            Are you sure you want to mark <strong><?= e($srv['service_name']) ?></strong> as <strong>Available</strong>?
          </p>
          <div style="background: #ecfdf5; border: 1px solid #a7f3d0; border-radius: 6px; padding: 0.85rem; font-size: 0.85rem; color: #065f46; line-height: 1.45;">
            <strong>Operational Impact:</strong>
            <ul style="margin: 0.35rem 0 0 1.2rem; padding: 0;">
              <li>This service will immediately be made available for selection in customer appointment bookings.</li>
            </ul>
          </div>
        <?php endif; ?>
      </div>
      <div class="modal-foot" style="display: flex; justify-content: flex-end; gap: 0.5rem; border-top: 1px solid var(--border, #e5e7eb); padding-top: 1rem;">
        <button type="button" class="btn ghost btn-sm" data-modal-close>Cancel</button>
        <?php if ($isAvail): ?>
          <button type="submit" class="btn btn-sm" style="background: #dc2626; color: white; border-color: #dc2626;">
            Confirm (Mark Unavailable)
          </button>
        <?php else: ?>
          <button type="submit" class="btn primary btn-sm">
            Confirm (Mark Available)
          </button>
        <?php endif; ?>
      </div>
    </form>
  </dialog>
<?php endforeach; ?>
