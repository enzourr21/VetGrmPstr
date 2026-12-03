<?php
/**
 * Shared top-layer Appointment Details Modal + stacked Pet Information Modal
 * Included on Salon Worker / Staff appointment listing pages (/staff/appointments and /staff/overview).
 */
$apptModalReturnTo = trim((string)($apptModalReturnTo ?? '/staff/appointments'));
?>
<style>
  /* Top-layer Staff Appointment Details Modal */
  dialog.staff-appt-dialog {
    width: min(920px, calc(100vw - 2rem));
    max-height: calc(100vh - 3rem);
    margin: auto;
    padding: 0;
    border: 1px solid var(--line, #e2e8e5);
    border-radius: var(--radius-lg, 1rem);
    background: var(--surface, #ffffff);
    color: var(--ink, #131c18);
    box-shadow: 0 24px 64px rgba(12, 18, 16, 0.24);
    overflow: hidden;
  }
  dialog.staff-appt-dialog[open] {
    display: flex;
    flex-direction: column;
  }
  #staff-appointment-modal-content {
    display: flex;
    flex-direction: column;
    min-height: 0;
    flex: 1 1 auto;
    overflow: hidden;
  }
  dialog.staff-appt-dialog::backdrop {
    background: rgba(12, 18, 16, 0.48);
    backdrop-filter: blur(2px);
  }
  .staff-appt-modal-head {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 0.75rem;
    padding: 1rem 1.35rem;
    border-bottom: 1px solid var(--line, #e2e8e5);
    background: var(--surface, #ffffff);
    flex-shrink: 0;
  }
  .staff-appt-modal-title-group {
    display: flex;
    align-items: center;
    gap: 0.65rem;
    flex-wrap: wrap;
    min-width: 0;
  }
  .staff-appt-modal-title-group h2 {
    margin: 0;
    font-size: 1.15rem;
    font-weight: 700;
    color: var(--ink-strong, #0c1210);
  }
  .staff-appt-modal-close {
    appearance: none;
    border: 0;
    background: transparent;
    color: var(--muted, #62706a);
    width: 34px;
    height: 34px;
    border-radius: 999px;
    font-size: 1.35rem;
    line-height: 1;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    cursor: pointer;
    flex-shrink: 0;
    transition: background-color 140ms ease, color 140ms ease;
  }
  .staff-appt-modal-close:hover {
    background: var(--surface-subtle, #f4f7f5);
    color: var(--ink-strong, #0c1210);
  }
  .staff-appt-modal-body {
    padding: 1.25rem 1.35rem 1.45rem;
    overflow-y: auto;
    display: flex;
    flex-direction: column;
    gap: 1.35rem;
    text-align: left;
  }
  .staff-appt-modal-foot {
    display: flex;
    align-items: center;
    justify-content: flex-end;
    gap: 0.5rem;
    padding: 0.9rem 1.35rem;
    border-top: 1px solid var(--line, #e2e8e5);
    background: var(--surface-raised, #f9fbfa);
    flex-shrink: 0;
  }
  .staff-appt-modal-loading {
    padding: 2.5rem 1.5rem;
    text-align: center;
    color: var(--muted, #62706a);
    font-size: 0.92rem;
  }

  /* Shared Appointment Details + Per-Pet Vertical Service Cards */
  .appt-modal-section-label {
    margin: 0 0 0.7rem;
    font-size: 0.74rem;
    font-weight: 700;
    text-transform: uppercase;
    letter-spacing: 0.06em;
    color: var(--muted, #62706a);
  }
  .appt-details-section.is-flat {
    padding-bottom: 1.2rem;
    border-bottom: 1px solid var(--line, #e2e8e5);
  }
  .appt-details-section.is-flat .appt-details-grid {
    padding: 0;
  }
  .appt-details-section.is-flat .appt-details-extra {
    padding: 0.85rem 0 0;
    margin-top: 0.9rem;
    background: transparent;
  }
  .appt-details-grid {
    display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr));
    gap: 0.95rem 1.75rem;
  }
  .appt-meta-item {
    display: flex;
    flex-direction: column;
    gap: 0.18rem;
    min-width: 0;
  }
  .appt-meta-label {
    font-size: 0.72rem;
    font-weight: 700;
    text-transform: uppercase;
    letter-spacing: 0.05em;
    color: var(--muted, #62706a);
  }
  .appt-meta-value {
    font-size: 0.94rem;
    font-weight: 600;
    color: var(--ink-strong, #0c1210);
    word-break: break-word;
  }
  .appt-meta-sub {
    font-size: 0.85rem;
    color: var(--ink-secondary, #37433e);
    line-height: 1.45;
    word-break: break-word;
  }
  .appt-details-extra {
    border-top: 1px solid var(--line, #e2e8e5);
    display: flex;
    flex-direction: column;
    gap: 0.65rem;
  }
  .appt-details-notes {
    margin: 0;
    font-size: 0.88rem;
    color: var(--ink-secondary, #37433e);
    white-space: pre-line;
    line-height: 1.5;
  }
  .appt-details-cancel-note {
    margin: 0;
    padding: 0.6rem 0.85rem;
    border-radius: var(--radius-sm, 0.5rem);
    background: var(--err-bg, #fdecec);
    border: 1px solid var(--err-border, #f4b8bc);
    color: var(--err, #b4232a);
    font-size: 0.85rem;
  }
  .appt-section-bar {
    display: flex;
    align-items: baseline;
    justify-content: space-between;
    gap: 0.75rem;
    margin-bottom: 0.8rem;
  }
  .appt-section-hint {
    font-size: 0.78rem;
    color: var(--muted, #62706a);
  }
  .appt-empty-services {
    padding: 1rem;
    border-radius: var(--radius-md, 0.75rem);
    background: var(--surface-subtle, #f4f7f5);
    color: var(--muted, #62706a);
    font-size: 0.88rem;
  }

  /* 3 cards per row when multiple pets; balanced vertical card when single pet */
  .appt-pet-grid {
    display: grid;
    grid-template-columns: repeat(3, minmax(0, 1fr));
    gap: 0.95rem;
    align-items: stretch;
  }
  .appt-pet-grid.is-single {
    grid-template-columns: minmax(250px, 310px);
  }
  .appt-pet-svc-card {
    display: flex;
    flex-direction: column;
    background: var(--surface, #ffffff);
    border: 1px solid var(--line, #e2e8e5);
    border-radius: var(--radius-lg, 1rem);
    overflow: hidden;
    cursor: pointer;
    text-align: left;
    transition: transform 160ms ease, border-color 160ms ease, box-shadow 160ms ease;
  }
  .appt-pet-svc-card:hover {
    transform: translateY(-2px);
    border-color: var(--brand-border, rgba(13, 110, 87, 0.24));
    box-shadow: 0 8px 20px rgba(12, 18, 16, 0.08);
  }
  .appt-pet-svc-card:focus-visible {
    outline: none;
    border-color: var(--brand, #0d6e57);
    box-shadow: 0 0 0 3px var(--brand-ring, rgba(13, 110, 87, 0.2));
  }
  .appt-pet-media {
    position: relative;
    width: 100%;
    height: 150px;
    background: var(--surface-tint, #eef6f3);
    border-bottom: 1px solid var(--line, #e2e8e5);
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
    color: var(--brand, #0d6e57);
    opacity: 0.72;
  }
  .appt-pet-species-tag {
    position: absolute;
    top: 0.6rem;
    right: 0.6rem;
    padding: 0.14rem 0.52rem;
    border-radius: 999px;
    background: rgba(255, 255, 255, 0.92);
    border: 1px solid var(--line, #e2e8e5);
    font-size: 0.7rem;
    font-weight: 700;
    color: var(--ink-secondary, #37433e);
  }
  .appt-pet-body {
    padding: 0.9rem 1rem 0.95rem;
    display: flex;
    flex-direction: column;
    flex: 1 1 auto;
  }
  .appt-pet-title {
    margin: 0;
    font-size: 1rem;
    font-weight: 700;
    color: var(--ink-strong, #0c1210);
    line-height: 1.25;
  }
  .appt-pet-breed {
    margin: 0.14rem 0 0;
    font-size: 0.82rem;
    color: var(--muted, #62706a);
    line-height: 1.3;
  }
  .appt-pet-services-block {
    margin-top: 0.8rem;
    padding-top: 0.7rem;
    border-top: 1px solid var(--line, #e2e8e5);
    display: flex;
    flex-direction: column;
    gap: 0.42rem;
    flex: 1 1 auto;
  }
  .appt-pet-services-label {
    font-size: 0.68rem;
    font-weight: 700;
    text-transform: uppercase;
    letter-spacing: 0.05em;
    color: var(--muted, #62706a);
    margin-bottom: 0.08rem;
  }
  .appt-pet-svc-item {
    display: flex;
    flex-direction: column;
    gap: 0.16rem;
    padding: 0.48rem 0.62rem;
    border-radius: var(--radius-sm, 0.5rem);
    background: var(--surface-subtle, #f4f7f5);
    border: 1px solid var(--line, #e2e8e5);
  }
  .appt-pet-svc-item-name {
    font-size: 0.86rem;
    font-weight: 600;
    color: var(--ink-strong, #0c1210);
    line-height: 1.3;
  }
  .appt-pet-svc-item-meta {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 0.5rem;
    font-size: 0.76rem;
    color: var(--muted, #62706a);
    font-variant-numeric: tabular-nums;
  }
  .appt-pet-svc-item-price {
    font-weight: 700;
    color: var(--brand-text, #0d6e57);
  }
  .appt-pet-card-foot {
    margin-top: 0.8rem;
    padding-top: 0.55rem;
    border-top: 1px solid var(--line, #e2e8e5);
    display: flex;
    align-items: center;
    justify-content: space-between;
    font-size: 0.76rem;
    font-weight: 600;
    color: var(--brand-text, #0d6e57);
  }

  /* Stacked Pet Information Top-Layer Dialog */
  dialog.pet-info-dialog {
    width: min(560px, calc(100vw - 2rem));
    max-height: calc(100vh - 3rem);
    margin: auto;
    padding: 0;
    border: 1px solid var(--line, #e2e8e5);
    border-radius: var(--radius-lg, 1rem);
    background: var(--surface, #ffffff);
    color: var(--ink, #131c18);
    box-shadow: 0 24px 64px rgba(12, 18, 16, 0.28);
    overflow: hidden;
  }
  dialog.pet-info-dialog[open] {
    display: flex;
    flex-direction: column;
  }
  dialog.pet-info-dialog::backdrop {
    background: rgba(12, 18, 16, 0.45);
    backdrop-filter: blur(2px);
  }
  .pet-info-head {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 0.75rem;
    padding: 0.95rem 1.25rem;
    border-bottom: 1px solid var(--line, #e2e8e5);
    background: var(--surface, #ffffff);
    flex-shrink: 0;
  }
  .pet-info-head h3 {
    margin: 0;
    font-size: 1.05rem;
    font-weight: 700;
    color: var(--ink-strong, #0c1210);
  }
  .pet-info-close {
    appearance: none;
    border: 0;
    background: transparent;
    color: var(--muted, #62706a);
    width: 34px;
    height: 34px;
    border-radius: 999px;
    font-size: 1.35rem;
    line-height: 1;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    cursor: pointer;
    transition: background-color 140ms ease, color 140ms ease;
  }
  .pet-info-close:hover {
    background: var(--surface-subtle, #f4f7f5);
    color: var(--ink-strong, #0c1210);
  }
  .pet-info-body {
    padding: 1.2rem 1.25rem 1.35rem;
    overflow-y: auto;
    display: flex;
    flex-direction: column;
    gap: 1.05rem;
    text-align: left;
  }
  .pet-info-hero {
    display: flex;
    align-items: center;
    gap: 1rem;
  }
  .pet-info-avatar {
    width: 80px;
    height: 80px;
    border-radius: var(--radius-md, 0.75rem);
    background: var(--surface-tint, #eef6f3);
    border: 1px solid var(--line, #e2e8e5);
    display: flex;
    align-items: center;
    justify-content: center;
    overflow: hidden;
    flex-shrink: 0;
    color: var(--brand, #0d6e57);
  }
  .pet-info-avatar img {
    width: 100%;
    height: 100%;
    object-fit: cover;
    display: block;
  }
  .pet-info-hero-text h4 {
    margin: 0;
    font-size: 1.12rem;
    font-weight: 700;
    color: var(--ink-strong, #0c1210);
  }
  .pet-info-hero-text p {
    margin: 0.2rem 0 0;
    font-size: 0.86rem;
    color: var(--muted, #62706a);
  }
  .pet-info-grid {
    display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr));
    gap: 0.8rem 1.2rem;
    padding-top: 0.9rem;
    border-top: 1px solid var(--line, #e2e8e5);
  }
  .pet-info-notes-box {
    padding-top: 0.9rem;
    border-top: 1px solid var(--line, #e2e8e5);
  }
  .pet-info-notes-text {
    margin: 0.28rem 0 0;
    font-size: 0.88rem;
    color: var(--ink-secondary, #37433e);
    line-height: 1.5;
    white-space: pre-line;
  }
  .pet-info-services {
    padding-top: 0.9rem;
    border-top: 1px solid var(--line, #e2e8e5);
    display: flex;
    flex-direction: column;
    gap: 0.45rem;
  }

  @media (max-width: 820px) {
    .appt-pet-grid {
      grid-template-columns: repeat(2, minmax(0, 1fr));
    }
    .appt-pet-grid.is-single {
      grid-template-columns: minmax(250px, 340px);
    }
  }
  @media (max-width: 580px) {
    .staff-appt-modal-head,
    .staff-appt-modal-body,
    .staff-appt-modal-foot {
      padding-left: 1rem;
      padding-right: 1rem;
    }
    .appt-details-grid,
    .pet-info-grid,
    .appt-pet-grid,
    .appt-pet-grid.is-single {
      grid-template-columns: 1fr;
    }
  }
</style>

<dialog class="staff-appt-dialog" id="staff-appointment-modal" aria-labelledby="staff-appointment-modal-title" data-return-to="<?= e($apptModalReturnTo) ?>">
  <div id="staff-appointment-modal-content"></div>
</dialog>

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
  var apptDlg = document.getElementById('staff-appointment-modal');
  var apptContent = document.getElementById('staff-appointment-modal-content');
  var petDlg = document.getElementById('pet-info-dialog');
  var returnTo = apptDlg ? (apptDlg.getAttribute('data-return-to') || '') : '';
  var activeFetchId = 0;

  var pawSvg = '<svg width="34" height="34" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">'
    + '<circle cx="11" cy="4" r="2"></circle>'
    + '<circle cx="18" cy="8" r="2"></circle>'
    + '<circle cx="20" cy="16" r="2"></circle>'
    + '<path d="M9 10a5 5 0 0 1 5 5v3.5a3.5 3.5 0 0 1-6.84 1.045Q6.52 17.48 4.46 16.84A3.5 3.5 0 0 1 5.5 10Z"></path>'
    + '</svg>';

  window.openPetInfoDialog = function (cardEl) {
    if (!petDlg || !cardEl) return;
    var data = {};
    try {
      data = JSON.parse(cardEl.getAttribute('data-pet-info') || '{}');
    } catch (e) {
      return;
    }

    var avatarEl = petDlg.querySelector('[data-pet-modal-avatar]');
    var nameEl = petDlg.querySelector('[data-pet-modal-name]');
    var subEl = petDlg.querySelector('[data-pet-modal-subtitle]');
    var speciesEl = petDlg.querySelector('[data-pet-modal-species]');
    var breedEl = petDlg.querySelector('[data-pet-modal-breed]');
    var sexEl = petDlg.querySelector('[data-pet-modal-sex]');
    var weightEl = petDlg.querySelector('[data-pet-modal-weight]');
    var dobEl = petDlg.querySelector('[data-pet-modal-dob]');
    var colorEl = petDlg.querySelector('[data-pet-modal-color]');
    var notesEl = petDlg.querySelector('[data-pet-modal-notes]');
    var servicesEl = petDlg.querySelector('[data-pet-modal-services]');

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
    if (nameEl) nameEl.textContent = data.pet_name || 'Pet';
    if (subEl) subEl.textContent = [data.species, data.breed].filter(function (v) { return v && v !== 'Not specified'; }).join(' · ') || 'Registered Pet';
    if (speciesEl) speciesEl.textContent = data.species || 'Not specified';
    if (breedEl) breedEl.textContent = data.breed || 'Not specified';
    if (sexEl) sexEl.textContent = data.sex || 'Not specified';
    if (weightEl) weightEl.textContent = data.weight || 'Not recorded';
    if (dobEl) dobEl.textContent = data.dob || 'Not recorded';
    if (colorEl) colorEl.textContent = data.color_markings || 'Not recorded';
    if (notesEl) notesEl.textContent = data.notes || 'No special pet notes on file.';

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

    if (typeof petDlg.showModal === 'function') petDlg.showModal();
    else petDlg.setAttribute('open', '');
  };

  window.closePetInfoDialog = function () {
    if (!petDlg) return;
    if (typeof petDlg.close === 'function') petDlg.close();
    else petDlg.removeAttribute('open');
  };

  function bindPetInfoCards(container) {
    if (!container) return;
    container.querySelectorAll('[data-pet-info-card]').forEach(function (card) {
      card.addEventListener('click', function () {
        window.openPetInfoDialog(card);
      });
      card.addEventListener('keydown', function (ev) {
        if (ev.key === 'Enter' || ev.key === ' ') {
          ev.preventDefault();
          window.openPetInfoDialog(card);
        }
      });
    });
  }

  window.closeStaffAppointmentModal = function () {
    if (!apptDlg) return;
    if (typeof apptDlg.close === 'function') apptDlg.close();
    else apptDlg.removeAttribute('open');
  };

  window.openStaffAppointmentModal = function (href, apptIdLabel) {
    if (!apptDlg || !apptContent || !href) return;
    var reqId = ++activeFetchId;

    apptContent.innerHTML = ''
      + '<div class="staff-appt-modal-head">'
      + '  <div class="staff-appt-modal-title-group"><h2 id="staff-appointment-modal-title">' + (apptIdLabel ? 'Appointment #' + apptIdLabel : 'Appointment Details') + '</h2></div>'
      + '  <button type="button" class="staff-appt-modal-close" onclick="closeStaffAppointmentModal()" aria-label="Close">&times;</button>'
      + '</div>'
      + '<div class="staff-appt-modal-loading">Loading appointment details…</div>';

    if (!apptDlg.open) {
      if (typeof apptDlg.showModal === 'function') apptDlg.showModal();
      else apptDlg.setAttribute('open', '');
    }

    var sep = href.indexOf('?') === -1 ? '?' : '&';
    var url = href + sep + 'modal=1' + (returnTo ? '&return_to=' + encodeURIComponent(returnTo) : '');

    fetch(url, {
      credentials: 'same-origin',
      headers: { 'X-Requested-With': 'XMLHttpRequest' }
    })
      .then(function (resp) {
        if (!resp.ok) throw new Error('Unable to load appointment details (' + resp.status + ').');
        return resp.text();
      })
      .then(function (html) {
        if (reqId !== activeFetchId) return;
        apptContent.innerHTML = html;
        bindPetInfoCards(apptContent);
      })
      .catch(function (err) {
        if (reqId !== activeFetchId) return;
        apptContent.innerHTML = ''
          + '<div class="staff-appt-modal-head">'
          + '  <div class="staff-appt-modal-title-group"><h2 id="staff-appointment-modal-title">Appointment Details</h2></div>'
          + '  <button type="button" class="staff-appt-modal-close" onclick="closeStaffAppointmentModal()" aria-label="Close">&times;</button>'
          + '</div>'
          + '<div class="staff-appt-modal-loading" style="color: var(--err, #b4232a);">' + (err && err.message ? err.message : 'Unable to load appointment details.') + '</div>';
      });
  };

  if (apptDlg) {
    apptDlg.addEventListener('click', function (ev) {
      if (ev.target === apptDlg) window.closeStaffAppointmentModal();
    });
  }
  if (petDlg) {
    petDlg.addEventListener('click', function (ev) {
      if (ev.target === petDlg) window.closePetInfoDialog();
    });
  }

  document.querySelectorAll('tr[data-appointment-href]').forEach(function (row) {
    var href = row.getAttribute('data-appointment-href');
    var aid = row.getAttribute('data-appointment-id') || '';

    row.addEventListener('click', function (ev) {
      if (ev.target && ev.target.closest('button, form, input, select, textarea, label')) return;
      var link = ev.target ? ev.target.closest('a') : null;
      if (link) {
        if (ev.metaKey || ev.ctrlKey || ev.shiftKey || ev.altKey || ev.button === 1) return;
        ev.preventDefault();
      }
      if (window.getSelection && String(window.getSelection()).trim() !== '') return;
      if (href) window.openStaffAppointmentModal(href, aid);
    });

    row.addEventListener('keydown', function (ev) {
      if (ev.key === 'Enter' || ev.key === ' ') {
        if (ev.target && ev.target !== row && ev.target.closest('a, button, form, input, select, textarea, label')) return;
        ev.preventDefault();
        if (href) window.openStaffAppointmentModal(href, aid);
      }
    });
  });
})();
</script>
