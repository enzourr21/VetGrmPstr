<?php
$actionBase = !empty($isSuper) && !empty($unitId) ? '/manager/units/' . (int)$unitId . '/services' : '/manager/services';
$unitQuery = !empty($isSuper) && !empty($unitId) ? '?unit_id=' . (int)$unitId : '';
$q = $searchQuery ?? '';
$statusFilter = $selectedStatus ?? '';
$services = $services ?? [];
$pagination = $pagination ?? \App\Core\Pagination::resolve(count($services), 1, 15);
$totalMatching = (int)($pagination['total'] ?? count($services));
$paginationBasePath = $paginationBasePath ?? $actionBase;
$paginationQuery = $paginationQuery ?? [];
$paginationAriaLabel = 'Medical services pagination';
$errorModalId = (string)($errorModalId ?? '');
$errors = is_array($errors ?? null) ? $errors : [];
?>
<?php if (empty($services)): ?>
  <div class="empty" style="text-align: center; padding: 2.5rem 1rem;">
    <p style="margin: 0 0 0.5rem 0; font-size: 1.05rem; font-weight: 600;">No medical services found</p>
    <p class="muted" style="margin: 0 0 1rem 0;">No services match the selected filter criteria.</p>
    <?php if ($statusFilter !== '' || $q !== ''): ?>
      <a href="<?= e($actionBase . $unitQuery) ?>" class="btn secondary btn-sm" style="margin-right: 0.5rem;" data-async-link data-async-clear-form>Clear Filters</a>
    <?php endif; ?>
    <button type="button" class="btn primary btn-sm" data-modal-open="create-service-modal">+ Add Medical Service</button>
  </div>
<?php else: ?>
  <div class="table-wrap">
    <table class="vet-services-table">
      <thead>
        <tr>
          <th style="min-width: 180px; text-align: left;">Medical Service</th>
          <th style="min-width: 220px; text-align: left;">Clinical Description</th>
          <th style="width: 110px; text-align: right;">Base Price</th>
          <th style="width: 100px; text-align: center;">Availability</th>
          <th style="width: 96px; text-align: right;">Actions</th>
        </tr>
      </thead>
      <tbody>
        <?php foreach ($services as $srv): ?>
          <?php
            $isAvail = ($srv['service_status'] === 'active');
          ?>
          <tr id="service-row-<?= (int)$srv['service_id'] ?>">
            <td>
              <strong style="display: block; font-size: 0.92rem; font-weight: 650; word-break: break-word; color: var(--ink);"><?= e($srv['service_name']) ?></strong>
              <span class="meta-label" style="margin-top: 0.2rem;">Medical</span>
            </td>
            <td>
              <span style="font-size: 0.86rem; color: var(--muted); line-height: 1.4; display: block;">
                <?= e($srv['description'] ?: 'No clinical description recorded.') ?>
              </span>
            </td>
            <td class="tabular" style="text-align: right; font-weight: 700; color: var(--ink); white-space: nowrap; font-size: 0.92rem;">
              <?= peso((float)$srv['base_price']) ?>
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

<!-- Native <dialog> Modals: Edit & Toggle Per Service (Current Page Rows Only) -->
<?php foreach ($services as $srv): ?>
  <?php
    $srvId = (int)$srv['service_id'];
    $isAvail = ($srv['service_status'] === 'active');
    $editUrl = !empty($isSuper) && !empty($unitId)
      ? "/manager/units/$unitId/services/$srvId/update"
      : "/manager/services/$srvId/update";
    $statusUrl = !empty($isSuper) && !empty($unitId)
      ? "/manager/units/$unitId/services/$srvId/status"
      : "/manager/services/$srvId/status";
    $isThisEditError = ($errorModalId === 'edit-service-modal-' . $srvId && !empty($errors));
  ?>

  <dialog class="modal" id="edit-service-modal-<?= $srvId ?>" style="max-width: 520px;" aria-labelledby="edit-service-modal-title-<?= $srvId ?>" <?= $isThisEditError ? 'data-open-on-load="true"' : '' ?>>
    <div class="modal-head">
      <div>
        <p class="caption muted" style="margin: 0;">Edit Medical Service #<?= $srvId ?></p>
        <h3 id="edit-service-modal-title-<?= $srvId ?>" style="margin: 0.15rem 0 0 0;"><?= e($srv['service_name']) ?></h3>
      </div>
      <button type="button" class="btn ghost btn-sm" data-modal-close aria-label="Close dialog">&times;</button>
    </div>

    <form method="post"
          action="<?= e($editUrl) ?>"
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
          <label for="edit-service-name-<?= $srvId ?>" style="font-weight: 600; font-size: 0.88rem; display: block; margin-bottom: 0.35rem;">Service Name *</label>
          <input type="text" id="edit-service-name-<?= $srvId ?>" name="service_name" required maxlength="200"
                 value="<?= e($srv['service_name']) ?>"
                 style="width: 100%; height: 38px;">
          <p class="async-field-error" data-field-error="service_name" hidden></p>
        </div>

        <div class="field" style="margin: 0;">
          <label for="edit-base-price-<?= $srvId ?>" style="font-weight: 600; font-size: 0.88rem; display: block; margin-bottom: 0.35rem;">Base Price (₱) *</label>
          <input type="number" id="edit-base-price-<?= $srvId ?>" name="base_price" required min="0" step="0.01"
                 value="<?= e(number_format((float)$srv['base_price'], 2, '.', '')) ?>"
                 style="width: 100%; height: 38px;">
          <p class="async-field-error" data-field-error="base_price" hidden></p>
        </div>

        <div class="field" style="margin: 0;">
          <label for="edit-description-<?= $srvId ?>" style="font-weight: 600; font-size: 0.88rem; display: block; margin-bottom: 0.35rem;">Clinical Description</label>
          <textarea id="edit-description-<?= $srvId ?>" name="description" rows="3"
                    style="width: 100%; padding: 0.5rem; font-family: inherit; font-size: 0.88rem; border-radius: var(--radius-sm, 6px); border: 1px solid var(--line-strong); background: var(--surface); color: var(--ink);"><?= e($srv['description'] ?? '') ?></textarea>
        </div>
        <div data-snapshot-confirm hidden style="background: #eff6ff; border-left: 3px solid #3b82f6; padding: 0.65rem 0.85rem; border-radius: 4px; font-size: 0.85rem; color: #1e40af;">
          Changes will apply to future bookings only. Existing confirmed appointments will retain their original pricing and duration snapshots. Click <strong>Confirm &amp; Save</strong> to apply.
        </div>
      </div>

      <div class="modal-foot" style="display: flex; justify-content: flex-end; gap: 0.5rem;">
        <button type="button" class="btn ghost btn-sm" data-modal-close>Cancel</button>
        <button type="submit" class="btn primary btn-sm" data-save-changes-btn disabled>Save Changes</button>
      </div>
    </form>
  </dialog>

  <dialog class="modal" id="toggle-modal-<?= $srvId ?>" style="max-width: 460px;" aria-labelledby="toggle-modal-title-<?= $srvId ?>">
    <div class="modal-head">
      <div>
        <p class="caption muted" style="margin: 0;">Change Service Availability</p>
        <h3 id="toggle-modal-title-<?= $srvId ?>" style="margin: 0.15rem 0 0 0;"><?= $isAvail ? 'Mark as Unavailable' : 'Mark as Available' ?></h3>
      </div>
      <button type="button" class="btn ghost btn-sm" data-modal-close aria-label="Close dialog">&times;</button>
    </div>

    <form method="post"
          action="<?= e($statusUrl) ?>"
          id="form-toggle-service-<?= $srvId ?>"
          data-async-mutate
          data-async-target="manager-services-results"
          data-async-pending="Updating...">
      <?= \App\Core\CSRF::field() ?>
      <input type="hidden" name="status" value="<?= $isAvail ? 'inactive' : 'active' ?>">

      <div class="modal-body">
        <div class="async-form-errors" data-async-form-errors role="alert" hidden></div>
        <p style="margin: 0; font-size: 0.9rem; line-height: 1.5; color: var(--ink);">
          Are you sure you want to mark <strong><?= e($srv['service_name']) ?></strong> as
          <strong><?= $isAvail ? 'Unavailable' : 'Available' ?></strong>?
          <?php if ($isAvail): ?>
            This service will not be available for selection in future client appointment requests. Existing appointment records remain intact.
          <?php else: ?>
            This service will become immediately available for future client bookings.
          <?php endif; ?>
        </p>
      </div>

      <div class="modal-foot" style="display: flex; justify-content: flex-end; gap: 0.5rem;">
        <button type="button" class="btn ghost btn-sm" data-modal-close>Cancel</button>
        <button type="submit" class="btn btn-sm <?= $isAvail ? 'btn-danger' : 'primary' ?>" style="<?= $isAvail ? 'background: #dc2626; color: #fff; border-color: #dc2626;' : '' ?>">
          Confirm <?= $isAvail ? 'Disable' : 'Enable' ?>
        </button>
      </div>
    </form>
  </dialog>
<?php endforeach; ?>
