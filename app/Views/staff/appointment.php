<?php
$apptId = (int)$a['appointment_id'];
$statusName = (string)$a['status_name'];
$isWorkerView = !empty($isSalonWorker);
$nextWorkerStatus = $allowedNextStatus ?? null;
$showCancelBtn = !empty($canCancel) && \App\Services\GroomingWorkflowService::isCancellableStatus($statusName);
$cancelReasons = $cancellationReasons ?? \App\Services\GroomingWorkflowService::CANCELLATION_REASONS;
$statusClass = match ($statusName) {
    'Confirmed', 'Completed', 'In Progress' => 'ok',
    'Pending', 'Awaiting Customer Response' => 'warn',
    'Cancelled', 'Rejected' => 'err',
    default => '',
};
$nonCancelNext = !$isWorkerView
    ? array_values(array_filter($next ?? [], static fn(string $n): bool => $n !== 'Cancelled' && $n !== 'No-Show'))
    : [];
?>
<style>
  .appt-detail-wrap {
    max-width: 980px;
    margin: 0 auto;
    text-align: left;
  }
  .appt-detail-head {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    justify-content: space-between;
    gap: 0.75rem 1rem;
    margin-bottom: 1.15rem;
  }
  .appt-detail-title-group {
    display: flex;
    align-items: center;
    gap: 0.65rem;
    flex-wrap: wrap;
  }
  .appt-detail-head h1 {
    margin: 0;
  }
  .appt-detail-head-actions {
    display: inline-flex;
    align-items: center;
    gap: 0.5rem;
    flex-wrap: wrap;
  }
  .appt-detail-head-actions form {
    display: inline-flex;
    margin: 0;
  }

  /* Unified Appointment Details Card */
  .appt-details-card {
    background: var(--surface);
    border: 1px solid var(--line);
    border-radius: var(--radius-lg);
    box-shadow: var(--shadow-xs, 0 1px 2px rgba(12, 18, 16, 0.04));
    overflow: hidden;
    margin-bottom: 1.5rem;
  }
  .appt-details-card-head {
    padding: 0.85rem 1.25rem;
    background: var(--surface-raised);
    border-bottom: 1px solid var(--line);
  }
  .appt-details-card-head h2 {
    margin: 0;
    font-size: 0.98rem;
    font-weight: 700;
    color: var(--ink-strong);
  }
  .appt-details-grid {
    display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr));
    gap: 1rem 1.75rem;
    padding: 1.15rem 1.25rem;
  }
  .appt-meta-item {
    display: flex;
    flex-direction: column;
    gap: 0.2rem;
    min-width: 0;
  }
  .appt-meta-label {
    font-size: 0.72rem;
    font-weight: 700;
    text-transform: uppercase;
    letter-spacing: 0.05em;
    color: var(--muted);
  }
  .appt-meta-value {
    font-size: 0.94rem;
    font-weight: 600;
    color: var(--ink-strong);
    word-break: break-word;
  }
  .appt-meta-sub {
    font-size: 0.85rem;
    color: var(--ink-secondary);
    line-height: 1.45;
    word-break: break-word;
  }
  .appt-details-extra {
    padding: 0.9rem 1.25rem 1.1rem;
    border-top: 1px solid var(--line);
    display: flex;
    flex-direction: column;
    gap: 0.65rem;
    background: var(--surface-raised);
  }
  .appt-details-notes {
    margin: 0;
    font-size: 0.88rem;
    color: var(--ink-secondary);
    white-space: pre-line;
    line-height: 1.5;
  }
  .appt-details-cancel-note {
    margin: 0;
    padding: 0.6rem 0.85rem;
    border-radius: var(--radius-sm);
    background: var(--err-bg);
    border: 1px solid var(--err-border);
    color: var(--err);
    font-size: 0.85rem;
  }
  .appt-section-bar {
    display: flex;
    align-items: baseline;
    justify-content: space-between;
    gap: 0.75rem;
    margin-bottom: 0.85rem;
  }
  .appt-section-bar h2 {
    margin: 0;
    font-size: 1.1rem;
    font-weight: 700;
    color: var(--ink-strong);
  }
  .appt-section-hint {
    font-size: 0.8rem;
    color: var(--muted);
  }
  .appt-empty-services {
    padding: 1rem;
    border-radius: var(--radius-md);
    background: var(--surface-subtle);
    color: var(--muted);
    font-size: 0.88rem;
  }

  /* 3 cards per row when multiple pets */
  .appt-pet-grid {
    display: grid;
    grid-template-columns: repeat(3, minmax(0, 1fr));
    gap: 1rem;
    align-items: stretch;
  }
  .appt-pet-grid.is-single {
    grid-template-columns: minmax(270px, 340px);
  }
  .appt-pet-svc-card {
    display: flex;
    flex-direction: column;
    background: var(--surface);
    border: 1px solid var(--line);
    border-radius: var(--radius-lg);
    overflow: hidden;
    box-shadow: var(--shadow-xs, 0 1px 2px rgba(12, 18, 16, 0.04));
    cursor: pointer;
    text-align: left;
    transition: transform 160ms ease, border-color 160ms ease, box-shadow 160ms ease;
  }
  .appt-pet-svc-card:hover {
    transform: translateY(-2px);
    border-color: var(--brand-border);
    box-shadow: 0 8px 22px rgba(12, 18, 16, 0.07);
  }
  .appt-pet-svc-card:focus-visible {
    outline: none;
    border-color: var(--brand);
    box-shadow: 0 0 0 3px var(--brand-ring);
  }
  .appt-pet-media {
    position: relative;
    width: 100%;
    height: 164px;
    background: var(--surface-tint);
    border-bottom: 1px solid var(--line);
    display: flex;
    align-items: center;
    justify-content: center;
    overflow: hidden;
  }
  .appt-pet-media img {
    width: 100%;
    height: 100%;
    object-fit: cover;
    display: block;
  }
  .appt-pet-media-placeholder {
    display: flex;
    align-items: center;
    justify-content: center;
    color: var(--brand);
    opacity: 0.72;
  }
  .appt-pet-species-tag {
    position: absolute;
    top: 0.65rem;
    right: 0.65rem;
    padding: 0.16rem 0.55rem;
    border-radius: 999px;
    background: rgba(255, 255, 255, 0.92);
    border: 1px solid var(--line);
    font-size: 0.72rem;
    font-weight: 700;
    color: var(--ink-secondary);
  }
  .appt-pet-body {
    padding: 0.95rem 1.05rem 1rem;
    display: flex;
    flex-direction: column;
    flex: 1 1 auto;
  }
  .appt-pet-title {
    margin: 0;
    font-size: 1.04rem;
    font-weight: 700;
    color: var(--ink-strong);
    line-height: 1.25;
  }
  .appt-pet-breed {
    margin: 0.16rem 0 0;
    font-size: 0.83rem;
    color: var(--muted);
    line-height: 1.3;
  }
  .appt-pet-services-block {
    margin-top: 0.85rem;
    padding-top: 0.75rem;
    border-top: 1px solid var(--line);
    display: flex;
    flex-direction: column;
    gap: 0.45rem;
    flex: 1 1 auto;
  }
  .appt-pet-services-label {
    font-size: 0.69rem;
    font-weight: 700;
    text-transform: uppercase;
    letter-spacing: 0.05em;
    color: var(--muted);
    margin-bottom: 0.1rem;
  }
  .appt-pet-svc-item {
    display: flex;
    flex-direction: column;
    gap: 0.18rem;
    padding: 0.5rem 0.65rem;
    border-radius: var(--radius-sm);
    background: var(--surface-subtle);
    border: 1px solid var(--line);
  }
  .appt-pet-svc-item-name {
    font-size: 0.87rem;
    font-weight: 600;
    color: var(--ink-strong);
    line-height: 1.3;
  }
  .appt-pet-svc-item-meta {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 0.5rem;
    font-size: 0.77rem;
    color: var(--muted);
    font-variant-numeric: tabular-nums;
  }
  .appt-pet-svc-item-price {
    font-weight: 700;
    color: var(--brand-text);
  }
  .appt-pet-card-foot {
    margin-top: 0.85rem;
    padding-top: 0.6rem;
    border-top: 1px solid var(--line);
    display: flex;
    align-items: center;
    justify-content: space-between;
    font-size: 0.78rem;
    font-weight: 600;
    color: var(--brand-text);
  }

  /* Pet Information Top-Layer Dialog */
  dialog.pet-info-dialog {
    width: min(560px, calc(100vw - 2rem));
    max-height: calc(100vh - 3rem);
    margin: auto;
    padding: 0;
    border: 1px solid var(--line);
    border-radius: var(--radius-lg);
    background: var(--surface);
    color: var(--ink);
    box-shadow: 0 24px 60px rgba(12, 18, 16, 0.24);
    overflow: hidden;
  }
  dialog.pet-info-dialog[open] {
    display: flex;
    flex-direction: column;
  }
  dialog.pet-info-dialog::backdrop {
    background: rgba(12, 18, 16, 0.48);
    backdrop-filter: blur(2px);
  }
  .pet-info-head {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 0.75rem;
    padding: 0.95rem 1.25rem;
    border-bottom: 1px solid var(--line);
    background: var(--surface);
    flex-shrink: 0;
  }
  .pet-info-head h3 {
    margin: 0;
    font-size: 1.05rem;
    font-weight: 700;
    color: var(--ink-strong);
  }
  .pet-info-close {
    appearance: none;
    border: 0;
    background: transparent;
    color: var(--muted);
    width: 34px;
    height: 34px;
    border-radius: 999px;
    font-size: 1.35rem;
    line-height: 1;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    cursor: pointer;
  }
  .pet-info-close:hover {
    background: var(--surface-subtle);
    color: var(--ink-strong);
  }
  .pet-info-body {
    padding: 1.2rem 1.25rem 1.35rem;
    overflow-y: auto;
    display: flex;
    flex-direction: column;
    gap: 1.1rem;
  }
  .pet-info-hero {
    display: flex;
    align-items: center;
    gap: 1rem;
  }
  .pet-info-avatar {
    width: 82px;
    height: 82px;
    border-radius: var(--radius-md);
    background: var(--surface-tint);
    border: 1px solid var(--line);
    display: flex;
    align-items: center;
    justify-content: center;
    overflow: hidden;
    flex-shrink: 0;
    color: var(--brand);
  }
  .pet-info-avatar img {
    width: 100%;
    height: 100%;
    object-fit: cover;
    display: block;
  }
  .pet-info-hero-text h4 {
    margin: 0;
    font-size: 1.15rem;
    font-weight: 700;
    color: var(--ink-strong);
  }
  .pet-info-hero-text p {
    margin: 0.2rem 0 0;
    font-size: 0.88rem;
    color: var(--muted);
  }
  .pet-info-grid {
    display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr));
    gap: 0.85rem 1.25rem;
    padding-top: 0.95rem;
    border-top: 1px solid var(--line);
  }
  .pet-info-notes-box,
  .pet-info-services {
    padding-top: 0.95rem;
    border-top: 1px solid var(--line);
  }
  .pet-info-notes-text {
    margin: 0.3rem 0 0;
    font-size: 0.88rem;
    color: var(--ink-secondary);
    line-height: 1.5;
    white-space: pre-line;
  }
  .pet-info-services {
    display: flex;
    flex-direction: column;
    gap: 0.45rem;
  }

  @media (max-width: 860px) {
    .appt-pet-grid {
      grid-template-columns: repeat(2, minmax(0, 1fr));
    }
    .appt-pet-grid.is-single {
      grid-template-columns: minmax(260px, 360px);
    }
  }
  @media (max-width: 600px) {
    .appt-details-grid,
    .pet-info-grid,
    .appt-pet-grid,
    .appt-pet-grid.is-single {
      grid-template-columns: 1fr;
    }
  }
</style>

<div class="appt-detail-wrap">
  <a class="breadcrumb-link" href="/staff/appointments"><span class="arrow-back" aria-hidden="true">&larr;</span> Back to list</a>

  <div class="appt-detail-head">
    <div class="appt-detail-title-group">
      <h1>Appointment #<?= $apptId ?></h1>
      <span class="status <?= e($statusClass) ?>"><?= e($statusName) ?></span>
    </div>

    <div class="appt-detail-head-actions" data-salon-worker-actions>
      <?php if ($isWorkerView): ?>
        <?php if ($nextWorkerStatus === 'In Progress'): ?>
          <form method="post" action="/staff/appointments/<?= $apptId ?>/start">
            <?= \App\Core\CSRF::field() ?>
            <button class="btn primary btn-sm" type="submit">Start Appointment</button>
          </form>
        <?php elseif ($nextWorkerStatus === 'Completed'): ?>
          <form method="post" action="/staff/appointments/<?= $apptId ?>/complete">
            <?= \App\Core\CSRF::field() ?>
            <button class="btn primary btn-sm" type="submit">Mark Completed</button>
          </form>
        <?php endif; ?>
        <?php if ($showCancelBtn): ?>
          <button type="button" class="btn ghost btn-sm" style="color: var(--err); border-color: var(--err);" id="open-cancel-dialog-btn" onclick="openGroomingCancelDialog()">Cancel</button>
        <?php endif; ?>
      <?php else: ?>
        <?php if ($nonCancelNext): ?>
          <form method="post" action="/staff/appointments/<?= $apptId ?>/status" class="row" style="gap: 0.45rem;">
            <?= \App\Core\CSRF::field() ?>
            <?php foreach ($nonCancelNext as $n): ?>
              <button class="btn btn-sm <?= $n === 'Rejected' ? 'danger' : '' ?>" type="submit" name="status" value="<?= e($n) ?>"><?= e($n) ?></button>
            <?php endforeach; ?>
          </form>
        <?php endif; ?>
        <?php if ($showCancelBtn): ?>
          <button type="button" class="btn ghost btn-sm" style="color: var(--err); border-color: var(--err);" id="open-cancel-dialog-btn" onclick="openGroomingCancelDialog()">Cancel</button>
        <?php endif; ?>
      <?php endif; ?>
    </div>
  </div>

  <?php
    $isModalPartial = false;
    require __DIR__ . '/_appointment_detail_parts.php';
  ?>
</div>

<!-- Pet Information Modal (Top-Layer Native Dialog) -->
<dialog class="pet-info-dialog" id="pet-info-dialog" aria-labelledby="pet-info-dialog-title">
  <div class="pet-info-head">
    <h3 id="pet-info-dialog-title">Pet Information</h3>
    <button type="button" class="pet-info-close" onclick="closePetInfoDialog()" aria-label="Close">&times;</button>
  </div>
  <div class="pet-info-body">
    <div class="pet-info-hero">
      <div class="pet-info-avatar" data-pet-modal-avatar></div>
      <div class="pet-info-hero-text">
        <h4 data-pet-modal-name></h4>
        <p data-pet-modal-subtitle></p>
      </div>
    </div>

    <div class="pet-info-grid">
      <div class="appt-meta-item">
        <span class="appt-meta-label">Species</span>
        <span class="appt-meta-value" data-pet-modal-species></span>
      </div>
      <div class="appt-meta-item">
        <span class="appt-meta-label">Breed</span>
        <span class="appt-meta-value" data-pet-modal-breed></span>
      </div>
      <div class="appt-meta-item">
        <span class="appt-meta-label">Sex</span>
        <span class="appt-meta-value" data-pet-modal-sex></span>
      </div>
      <div class="appt-meta-item">
        <span class="appt-meta-label">Weight</span>
        <span class="appt-meta-value tabular" data-pet-modal-weight></span>
      </div>
      <div class="appt-meta-item">
        <span class="appt-meta-label">Date of Birth</span>
        <span class="appt-meta-value tabular" data-pet-modal-dob></span>
      </div>
      <div class="appt-meta-item">
        <span class="appt-meta-label">Color / Markings</span>
        <span class="appt-meta-value" data-pet-modal-color></span>
      </div>
    </div>

    <div class="pet-info-notes-box">
      <span class="appt-meta-label">Pet Notes</span>
      <p class="pet-info-notes-text" data-pet-modal-notes></p>
    </div>

    <div class="pet-info-services">
      <span class="appt-meta-label">Requested Services</span>
      <div data-pet-modal-services style="display: flex; flex-direction: column; gap: 0.45rem;"></div>
    </div>
  </div>
</dialog>

<script>
(function () {
  var dlg = document.getElementById('pet-info-dialog');
  var pawSvg = '<svg width="34" height="34" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">'
    + '<circle cx="11" cy="4" r="2"></circle>'
    + '<circle cx="18" cy="8" r="2"></circle>'
    + '<circle cx="20" cy="16" r="2"></circle>'
    + '<path d="M9 10a5 5 0 0 1 5 5v3.5a3.5 3.5 0 0 1-6.84 1.045Q6.52 17.48 4.46 16.84A3.5 3.5 0 0 1 5.5 10Z"></path>'
    + '</svg>';

  window.openPetInfoDialog = function (cardEl) {
    if (!dlg || !cardEl) return;
    var data = {};
    try { data = JSON.parse(cardEl.getAttribute('data-pet-info') || '{}'); } catch (e) { return; }

    var avatarEl = dlg.querySelector('[data-pet-modal-avatar]');
    if (avatarEl) {
      avatarEl.innerHTML = '';
      if (data.image_url) {
        var img = document.createElement('img');
        img.src = data.image_url;
        img.alt = data.pet_name || 'Pet';
        avatarEl.appendChild(img);
      } else {
        avatarEl.innerHTML = pawSvg;
      }
    }
    var setText = function (sel, val) { var el = dlg.querySelector(sel); if (el) el.textContent = val; };
    setText('[data-pet-modal-name]', data.pet_name || 'Pet');
    setText('[data-pet-modal-subtitle]', [data.species, data.breed].filter(function (v) { return v && v !== 'Not specified'; }).join(' · ') || 'Registered Pet');
    setText('[data-pet-modal-species]', data.species || 'Not specified');
    setText('[data-pet-modal-breed]', data.breed || 'Not specified');
    setText('[data-pet-modal-sex]', data.sex || 'Not specified');
    setText('[data-pet-modal-weight]', data.weight || 'Not recorded');
    setText('[data-pet-modal-dob]', data.dob || 'Not recorded');
    setText('[data-pet-modal-color]', data.color_markings || 'Not recorded');
    setText('[data-pet-modal-notes]', data.notes || 'No special pet notes on file.');

    var servicesEl = dlg.querySelector('[data-pet-modal-services]');
    if (servicesEl) {
      servicesEl.innerHTML = '';
      var svcs = Array.isArray(data.services) ? data.services : [];
      if (svcs.length === 0) {
        var empty = document.createElement('span');
        empty.className = 'muted';
        empty.style.fontSize = '0.85rem';
        empty.textContent = 'No services listed.';
        servicesEl.appendChild(empty);
      } else {
        svcs.forEach(function (sv) {
          var row = document.createElement('div');
          row.className = 'appt-pet-svc-item';
          var name = document.createElement('span');
          name.className = 'appt-pet-svc-item-name';
          name.textContent = sv.service_name || '';
          var meta = document.createElement('span');
          meta.className = 'appt-pet-svc-item-meta';
          var dur = document.createElement('span');
          dur.textContent = sv.duration || '';
          meta.appendChild(dur);
          if (sv.price) {
            var pr = document.createElement('span');
            pr.className = 'appt-pet-svc-item-price';
            pr.textContent = sv.price;
            meta.appendChild(pr);
          }
          row.appendChild(name);
          row.appendChild(meta);
          servicesEl.appendChild(row);
        });
      }
    }

    if (typeof dlg.showModal === 'function') dlg.showModal();
    else dlg.setAttribute('open', '');
  };

  window.closePetInfoDialog = function () {
    if (!dlg) return;
    if (typeof dlg.close === 'function') dlg.close();
    else dlg.removeAttribute('open');
  };

  if (dlg) {
    dlg.addEventListener('click', function (ev) {
      if (ev.target === dlg) window.closePetInfoDialog();
    });
  }

  document.querySelectorAll('[data-pet-info-card]').forEach(function (card) {
    card.addEventListener('click', function () { window.openPetInfoDialog(card); });
    card.addEventListener('keydown', function (ev) {
      if (ev.key === 'Enter' || ev.key === ' ') {
        ev.preventDefault();
        window.openPetInfoDialog(card);
      }
    });
  });
})();
</script>

<?php if ($showCancelBtn): ?>
<dialog class="modal" id="grooming-cancel-dialog" aria-labelledby="grooming-cancel-dialog-title">
  <div class="modal-head">
    <h3 id="grooming-cancel-dialog-title" style="margin: 0;">Cancel Appointment #<?= $apptId ?></h3>
    <button type="button" class="btn ghost btn-sm" onclick="closeGroomingCancelDialog()" aria-label="Close">&times;</button>
  </div>
  <form method="post" action="/staff/appointments/<?= $apptId ?>/cancel" style="padding: 1.25rem;">
    <?= \App\Core\CSRF::field() ?>
    <p class="muted" style="margin-top: 0;">Select a cancellation reason and confirm to cancel this appointment.</p>
    <div class="field" style="margin-bottom: 1rem;">
      <label for="grooming-cancel-reason" style="display: block; font-weight: 600; margin-bottom: 0.35rem;">Cancellation Reason *</label>
      <select id="grooming-cancel-reason" name="cancellation_reason" required style="width: 100%;">
        <option value="">-- Select a reason --</option>
        <?php foreach ($cancelReasons as $cr): ?>
          <option value="<?= e($cr) ?>"><?= e($cr) ?></option>
        <?php endforeach; ?>
      </select>
    </div>
    <div class="row" style="justify-content: flex-end; gap: 0.5rem;">
      <button type="button" class="btn ghost btn-sm" onclick="closeGroomingCancelDialog()">Keep Appointment</button>
      <button type="submit" class="btn danger btn-sm">Confirm Cancellation</button>
    </div>
  </form>
</dialog>

<script>
function openGroomingCancelDialog() {
  var dlg = document.getElementById('grooming-cancel-dialog');
  var sel = document.getElementById('grooming-cancel-reason');
  if (!dlg) return;
  if (sel) sel.value = '';
  if (typeof dlg.showModal === 'function') dlg.showModal();
  else dlg.setAttribute('open', '');
}
function closeGroomingCancelDialog() {
  var dlg = document.getElementById('grooming-cancel-dialog');
  if (!dlg) return;
  if (typeof dlg.close === 'function') dlg.close();
  else dlg.removeAttribute('open');
}
</script>
<?php endif; ?>
