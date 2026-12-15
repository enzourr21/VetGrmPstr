<?php
$title = $title ?? 'Billing · Veterinary Clinic Receptionist';
$ongoing = $ongoingAppointments ?? [];
$completed = $recentlyCompleted ?? [];
$catalogServices = $medicalServices ?? [];
$csrfToken = \App\Core\CSRF::token();
?>

<style>
  .vc-bill-modal {
    max-width: 1180px;
    width: calc(100vw - 2rem);
    padding: 0;
    border: none;
    border-radius: 14px;
    overflow: hidden;
  }
  .vc-bill-modal::backdrop {
    background: rgba(15, 23, 42, 0.55);
  }
  .vc-bill-shell {
    display: flex;
    flex-direction: column;
    max-height: 92vh;
    background: #ffffff;
  }
  .vc-bill-head {
    display: flex;
    justify-content: space-between;
    align-items: center;
    gap: 1rem;
    padding: 1rem 1.4rem;
    border-bottom: 1px solid #e5e7eb;
    background: #f8fafc;
  }
  .vc-bill-body {
    overflow-y: auto;
    padding: 1.25rem 1.4rem;
    flex: 1;
  }
  .vc-bill-grid {
    display: grid;
    grid-template-columns: minmax(320px, 0.92fr) minmax(420px, 1.35fr);
    gap: 1.25rem;
    align-items: start;
  }
  @media (max-width: 960px) {
    .vc-bill-grid {
      grid-template-columns: 1fr;
    }
  }
  .vc-ref-panel {
    background: #f8fafc;
    border: 1px solid #e2e8f0;
    border-radius: 10px;
    padding: 1rem 1.1rem;
    display: flex;
    flex-direction: column;
    gap: 0.9rem;
  }
  .vc-ref-header {
    border-bottom: 1px solid #e2e8f0;
    padding-bottom: 0.75rem;
  }
  .vc-ref-badges {
    display: flex;
    flex-wrap: wrap;
    gap: 0.4rem;
    margin-top: 0.45rem;
  }
  .vc-pill {
    display: inline-flex;
    align-items: center;
    padding: 0.18rem 0.55rem;
    border-radius: 999px;
    font-size: 0.72rem;
    font-weight: 700;
    letter-spacing: 0.02em;
    border: 1px solid transparent;
  }
  .vc-pill-finalized { background: #dcfce7; color: #166534; border-color: #bbf7d0; }
  .vc-pill-open { background: #fef3c7; color: #92400e; border-color: #fde68a; }
  .vc-pill-track-std { background: #e0f2fe; color: #075985; border-color: #bae6fd; }
  .vc-pill-track-nurse { background: #ede9fe; color: #5b21b6; border-color: #ddd6fe; }
  .vc-pill-readonly { background: #f1f5f9; color: #475569; border-color: #cbd5e1; }
  .vc-amber-notice {
    background: #fffbeb;
    border: 1px solid #fcd34d;
    color: #92400e;
    border-radius: 8px;
    padding: 0.65rem 0.85rem;
    font-size: 0.82rem;
    font-weight: 600;
    line-height: 1.4;
  }
  .vc-ref-section {
    background: #ffffff;
    border: 1px solid #e2e8f0;
    border-radius: 8px;
    padding: 0.75rem 0.85rem;
  }
  .vc-ref-section h4 {
    margin: 0 0 0.5rem 0;
    font-size: 0.78rem;
    text-transform: uppercase;
    letter-spacing: 0.05em;
    color: #475569;
  }
  .vc-ref-list {
    list-style: none;
    margin: 0;
    padding: 0;
    display: flex;
    flex-direction: column;
    gap: 0.5rem;
  }
  .vc-ref-item {
    display: flex;
    justify-content: space-between;
    align-items: center;
    gap: 0.65rem;
    padding: 0.45rem 0.55rem;
    background: #f8fafc;
    border: 1px solid #e5e7eb;
    border-radius: 6px;
    font-size: 0.82rem;
  }
  .vc-copy-btn {
    white-space: nowrap;
    font-size: 0.72rem;
    font-weight: 700;
    padding: 0.28rem 0.55rem;
    border-radius: 6px;
    border: 1px solid #0e8a75;
    background: #ecfdf5;
    color: #065f46;
    cursor: pointer;
    transition: background 0.15s ease;
  }
  .vc-copy-btn:hover {
    background: #d1fae5;
  }
  .vc-builder-panel {
    display: flex;
    flex-direction: column;
    gap: 1rem;
  }
  .vc-builder-card {
    background: #ffffff;
    border: 1px solid #e2e8f0;
    border-radius: 10px;
    padding: 0.95rem 1.05rem;
  }
  .vc-builder-card-head {
    display: flex;
    justify-content: space-between;
    align-items: center;
    gap: 0.75rem;
    margin-bottom: 0.65rem;
    flex-wrap: wrap;
  }
  .vc-builder-card-head h3 {
    margin: 0;
    font-size: 0.95rem;
    color: #0f172a;
  }
  .vc-picker-wrap {
    position: relative;
    margin-bottom: 0.75rem;
  }
  .vc-picker-dropdown {
    position: absolute;
    z-index: 30;
    top: calc(100% + 4px);
    left: 0;
    right: 0;
    max-height: 220px;
    overflow-y: auto;
    background: #ffffff;
    border: 1px solid #cbd5e1;
    border-radius: 8px;
    box-shadow: 0 10px 25px rgba(15, 23, 42, 0.14);
    display: none;
  }
  .vc-picker-option {
    display: flex;
    justify-content: space-between;
    align-items: center;
    gap: 0.75rem;
    width: 100%;
    text-align: left;
    padding: 0.55rem 0.8rem;
    border: none;
    border-bottom: 1px solid #f1f5f9;
    background: #ffffff;
    cursor: pointer;
    font-size: 0.84rem;
  }
  .vc-picker-option:hover {
    background: #f0fdf4;
  }
  .vc-line-table {
    width: 100%;
    border-collapse: collapse;
    font-size: 0.83rem;
  }
  .vc-line-table th {
    text-align: left;
    padding: 0.45rem 0.5rem;
    font-size: 0.72rem;
    text-transform: uppercase;
    letter-spacing: 0.04em;
    color: #64748b;
    border-bottom: 1px solid #e2e8f0;
    background: #f8fafc;
  }
  .vc-line-table td {
    padding: 0.45rem 0.5rem;
    border-bottom: 1px solid #f1f5f9;
    vertical-align: middle;
  }
  .vc-line-table input[type="number"],
  .vc-line-table input[type="text"] {
    width: 100%;
    padding: 0.32rem 0.45rem;
    font-size: 0.83rem;
    border: 1px solid #cbd5e1;
    border-radius: 6px;
    box-sizing: border-box;
  }
  .vc-line-table input[readonly] {
    background: #f1f5f9;
    color: #475569;
    cursor: not-allowed;
  }
  .vc-remove-btn {
    border: none;
    background: transparent;
    color: #dc2626;
    font-size: 1.05rem;
    font-weight: 700;
    cursor: pointer;
    padding: 0.15rem 0.4rem;
    border-radius: 4px;
  }
  .vc-remove-btn:hover {
    background: #fee2e2;
  }
  .vc-totals-box {
    background: #f8fafc;
    border: 1.5px solid #cbd5e1;
    border-radius: 10px;
    padding: 1rem 1.15rem;
  }
  .vc-total-row {
    display: flex;
    justify-content: space-between;
    align-items: baseline;
    padding: 0.25rem 0;
    font-size: 0.88rem;
    color: #334155;
  }
  .vc-total-grand {
    display: flex;
    justify-content: space-between;
    align-items: baseline;
    margin-top: 0.45rem;
    padding-top: 0.55rem;
    border-top: 1px dashed #cbd5e1;
    font-size: 1.12rem;
    font-weight: 800;
    color: #0f172a;
  }
  .vc-total-grand .vc-grand-val {
    font-size: 1.35rem;
    color: #0e8a75;
  }
  .vc-waiver-box {
    margin-top: 0.85rem;
    padding: 0.8rem 0.95rem;
    background: #fffbeb;
    border: 1px solid #fcd34d;
    border-radius: 8px;
  }
  .vc-payment-box {
    margin-top: 0.85rem;
    padding: 0.85rem 0.95rem;
    background: #ffffff;
    border: 1px solid #d1fae5;
    border-radius: 8px;
    display: grid;
    grid-template-columns: 1fr 1fr 1fr;
    gap: 0.75rem;
    align-items: end;
  }
  @media (max-width: 640px) {
    .vc-payment-box {
      grid-template-columns: 1fr;
    }
  }
  .vc-receipt-modal {
    max-width: 680px;
    width: calc(100vw - 2rem);
    padding: 0;
    border: none;
    border-radius: 12px;
    overflow: hidden;
  }
  .vc-receipt-section-title {
    margin: 1rem 0 0.45rem 0;
    font-size: 0.82rem;
    font-weight: 800;
    text-transform: uppercase;
    letter-spacing: 0.05em;
    color: #0f172a;
    border-bottom: 1px solid #e2e8f0;
    padding-bottom: 0.25rem;
  }
  @media print {
    body * { visibility: hidden !important; }
    #receipt-printable-area, #receipt-printable-area * { visibility: visible !important; }
    #receipt-printable-area {
      position: fixed;
      inset: 0;
      padding: 1.5rem;
      background: #ffffff;
      width: 100%;
    }
    .no-print { display: none !important; }
  }
</style>

<div class="page-head" style="margin-bottom: 1.5rem;">
  <div style="display: flex; justify-content: space-between; align-items: flex-start; flex-wrap: wrap; gap: 1rem; width: 100%;">
    <div>
      <p class="eyebrow">Veterinary Clinic Workspace</p>
      <h1>Billing &amp; Payments</h1>
      <p class="muted">Build post-visit hybrid invoices referencing clinical consultations, lock catalog service pricing, add administered medications, and issue itemized receipts.</p>
    </div>
    <div>
      <button type="button" class="btn primary" id="add-billing-btn" onclick="openAddBillingModal()">
        + Add Billing
      </button>
    </div>
  </div>
</div>

<!-- SECTION 1: Upcoming / Ongoing Appointments Card -->
<section class="card" style="margin-bottom: 1.5rem; padding: 1.5rem;">
  <div style="display: flex; justify-content: space-between; align-items: baseline; margin-bottom: 1rem;">
    <div>
      <h2 style="margin: 0; font-size: 1.25rem;">Active &amp; Unpaid Clinic Appointments (<?= count($ongoing) ?>)</h2>
    </div>
    <span class="caption muted"><?= date('F j, Y') ?></span>
  </div>

  <?php if (empty($ongoing)): ?>
    <div class="empty" style="padding: 2rem 1rem; text-align: center;">
      <p class="muted" style="margin: 0;">No active or unpaid medical appointments awaiting billing.</p>
    </div>
  <?php else: ?>
    <div style="overflow-x: auto; width: 100%;">
      <table style="width: 100%; border-collapse: collapse;">
        <thead>
          <tr style="border-bottom: 1px solid var(--color-border, #e5e7eb); text-align: left; background: var(--color-bg-subtle, #f9fafb);">
            <th style="padding: 0.65rem 1rem; font-size: 0.75rem; font-weight: 600; text-transform: uppercase;">Appt #</th>
            <th style="padding: 0.65rem 1rem; font-size: 0.75rem; font-weight: 600; text-transform: uppercase;">Customer &amp; Pet</th>
            <th style="padding: 0.65rem 1rem; font-size: 0.75rem; font-weight: 600; text-transform: uppercase;">Schedule</th>
            <th style="padding: 0.65rem 1rem; font-size: 0.75rem; font-weight: 600; text-transform: uppercase;">Draft Total</th>
            <th style="padding: 0.65rem 1rem; font-size: 0.75rem; font-weight: 600; text-transform: uppercase; text-align: center;">Status</th>
            <th style="padding: 0.65rem 1rem; font-size: 0.75rem; font-weight: 600; text-transform: uppercase; text-align: right;">Billing Action</th>
          </tr>
        </thead>
        <tbody>
          <?php foreach ($ongoing as $item): ?>
            <tr style="border-bottom: 1px solid var(--color-border, #f3f4f6);">
              <td style="padding: 0.75rem 1rem; font-weight: 700; color: var(--color-text, #111827);">
                #<?= (int)$item['appointment_id'] ?>
              </td>
              <td style="padding: 0.75rem 1rem;">
                <div style="font-weight: 600; color: var(--color-text, #111827);">
                  <?= e($item['customer_display_name']) ?>
                  <?php if (!empty($item['customer_id_display'])): ?>
                    <span class="caption muted">(#<?= (int)$item['customer_id_display'] ?>)</span>
                  <?php else: ?>
                    <span class="meta-label">Guest</span>
                  <?php endif; ?>
                </div>
                <div class="caption muted" style="margin-top: 0.15rem;">
                  🐾 <?= e($item['pets_summary']) ?>
                </div>
              </td>
              <td style="padding: 0.75rem 1rem;">
                <div style="font-weight: 500; color: var(--color-text, #374151);">
                  <?= e($item['formatted_date']) ?> · <?= e($item['time_coverage']) ?>
                </div>
              </td>
              <td style="padding: 0.75rem 1rem; font-weight: 700; color: #0f172a;">
                ₱<?= number_format((float)($item['invoice_total'] ?? 0), 2) ?>
              </td>
              <td style="padding: 0.75rem 1rem; text-align: center;">
                <span class="status <?= e($item['status_badge_class']) ?>">
                  <?= e($item['display_status']) ?>
                </span>
              </td>
              <td style="padding: 0.75rem 1rem; text-align: right;">
                <button type="button" class="btn primary btn-sm" onclick="startBillingForAppointment(<?= (int)$item['appointment_id'] ?>)">
                  Process Bill
                </button>
              </td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  <?php endif; ?>
</section>

<!-- SECTION 2: Recently Completed & Settled Appointments Card -->
<section class="card" style="margin-bottom: 2rem; padding: 1.5rem;">
  <div style="display: flex; justify-content: space-between; align-items: baseline; margin-bottom: 1rem;">
    <div>
      <h2 style="margin: 0; font-size: 1.25rem;">Recently Completed &amp; Settled Consultations (<?= count($completed) ?>)</h2>
    </div>
  </div>

  <?php if (empty($completed)): ?>
    <div class="empty" style="padding: 2rem 1rem; text-align: center;">
      <p class="muted" style="margin: 0;">No clinic appointments have been billed and paid yet.</p>
    </div>
  <?php else: ?>
    <div style="overflow-x: auto; width: 100%;">
      <table style="width: 100%; border-collapse: collapse;">
        <thead>
          <tr style="border-bottom: 1px solid var(--color-border, #e5e7eb); text-align: left; background: var(--color-bg-subtle, #f9fafb);">
            <th style="padding: 0.65rem 1rem; font-size: 0.75rem; font-weight: 600; text-transform: uppercase;">Invoice #</th>
            <th style="padding: 0.65rem 1rem; font-size: 0.75rem; font-weight: 600; text-transform: uppercase;">Appt #</th>
            <th style="padding: 0.65rem 1rem; font-size: 0.75rem; font-weight: 600; text-transform: uppercase;">Customer &amp; Pet</th>
            <th style="padding: 0.65rem 1rem; font-size: 0.75rem; font-weight: 600; text-transform: uppercase;">Method</th>
            <th style="padding: 0.65rem 1rem; font-size: 0.75rem; font-weight: 600; text-transform: uppercase; text-align: right;">Amount Settled</th>
            <th style="padding: 0.65rem 1rem; font-size: 0.75rem; font-weight: 600; text-transform: uppercase; text-align: center;">Status</th>
            <th style="padding: 0.65rem 1rem; font-size: 0.75rem; font-weight: 600; text-transform: uppercase; text-align: right;">Receipt</th>
          </tr>
        </thead>
        <tbody>
          <?php foreach ($completed as $c): ?>
            <tr style="border-bottom: 1px solid var(--color-border, #f3f4f6);">
              <td style="padding: 0.75rem 1rem; font-weight: 600; color: var(--color-text, #111827);">
                #INV-<?= (int)($c['invoice_id'] ?? 0) ?>
              </td>
              <td style="padding: 0.75rem 1rem; font-weight: 600; color: var(--brand, #0e8a75);">
                #<?= (int)$c['appointment_id'] ?>
              </td>
              <td style="padding: 0.75rem 1rem;">
                <div style="font-weight: 600; color: var(--color-text, #111827);">
                  <?= e($c['customer_display_name']) ?>
                </div>
                <div class="caption muted">🐾 <?= e($c['pets_summary']) ?></div>
              </td>
              <td style="padding: 0.75rem 1rem;">
                <span class="meta-label">
                  <?= !empty($c['is_waived']) ? 'Waived' : e(strtoupper((string)($c['payment_method'] ?? 'Cash'))) ?>
                </span>
              </td>
              <td style="padding: 0.75rem 1rem; text-align: right; font-weight: 700; color: #059669; font-size: 1rem;">
                ₱<?= number_format((float)($c['total_amount'] ?? 0), 2) ?>
              </td>
              <td style="padding: 0.75rem 1rem; text-align: center;">
                <?php if (!empty($c['is_waived'])): ?>
                  <span class="status warn">Waived · Paid</span>
                <?php else: ?>
                  <span class="status ok">Paid</span>
                <?php endif; ?>
              </td>
              <td style="padding: 0.75rem 1rem; text-align: right;">
                <button type="button" class="btn ghost btn-sm" onclick="openReceiptForAppointment(<?= (int)$c['appointment_id'] ?>)">
                  View Receipt
                </button>
              </td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  <?php endif; ?>
</section>

<!-- ========================================================================= -->
<!-- MODAL: HYBRID CONSULTATION-REFERENCED INVOICE BUILDER                     -->
<!-- ========================================================================= -->
<dialog class="vc-bill-modal" id="add-billing-modal" aria-labelledby="add-billing-modal-title">
  <div class="vc-bill-shell">
    <div class="vc-bill-head">
      <div>
        <h2 id="add-billing-modal-title" style="margin: 0; font-size: 1.2rem;">Unit-2 Hybrid Invoice Builder</h2>
        <div class="caption muted" id="b-header-subtitle">Select an unpaid appointment to build and settle its invoice.</div>
      </div>
      <div style="display: flex; align-items: center; gap: 0.5rem;">
        <button type="button" class="btn ghost btn-sm" id="b-change-appt-btn" style="display: none;" onclick="backToBillingSelection()">
          &larr; Change Appointment
        </button>
        <button type="button" class="btn ghost btn-sm" onclick="closeAddBillingModal()" style="font-size: 1.2rem; line-height: 1; padding: 0.25rem 0.55rem;" aria-label="Close modal">✕</button>
      </div>
    </div>

    <div class="vc-bill-body">
      <!-- STEP 1: Appointment Picker -->
      <div id="billing-step-1">
        <div style="margin-bottom: 1rem;">
          <span class="caption" style="font-weight: 700; display: block; margin-bottom: 0.4rem;">Select Appointment Type</span>
          <div style="display: flex; gap: 1.5rem;">
            <label style="display: flex; align-items: center; gap: 0.4rem; cursor: pointer; font-size: 0.92rem;">
              <input type="radio" name="billing_type" value="walkin" checked onchange="toggleBillingType('walkin')">
              <span><strong>Walk-in Customer</strong></span>
            </label>
            <label style="display: flex; align-items: center; gap: 0.4rem; cursor: pointer; font-size: 0.92rem;">
              <input type="radio" name="billing_type" value="reserved" onchange="toggleBillingType('reserved')">
              <span><strong>Reserved Booking</strong></span>
            </label>
          </div>
        </div>

        <div style="margin-bottom: 0.9rem;">
          <label id="billing-search-label" for="billing-search-input" class="caption" style="display: block; font-weight: 600; margin-bottom: 0.25rem;">
            Search Walk-in by Customer Name or Appt #
          </label>
          <div style="display: flex; gap: 0.5rem; align-items: center;">
            <div style="position: relative; flex: 1;">
              <input type="search" id="billing-search-input" placeholder="Enter customer name or Appt #..." style="width: 100%; padding-right: 2.2rem;" oninput="handleBillingSearchInput(this.value)">
              <span id="billing-search-spinner" style="position: absolute; right: 0.65rem; top: 50%; transform: translateY(-50%); font-size: 0.85rem; color: #6b7280; display: none;">⏳</span>
            </div>
            <button type="button" class="btn ghost btn-sm" onclick="runBillingSearchImmediate()">Refresh</button>
          </div>
        </div>

        <div id="billing-results-container" style="min-height: 200px; max-height: 360px; overflow-y: auto; display: flex; flex-direction: column; gap: 0.5rem; border: 1px dashed #cbd5e1; border-radius: 8px; padding: 0.65rem;">
        </div>
      </div>

      <!-- STEP 2: Two-Column Consultation Reference + Hybrid Invoice Builder -->
      <div id="billing-step-2" style="display: none;">
        <div id="b-feedback-banner" style="display: none; margin-bottom: 0.9rem; padding: 0.65rem 0.9rem; border-radius: 8px; font-size: 0.85rem; font-weight: 600;"></div>

        <div class="vc-bill-grid">
          <!-- LEFT COLUMN: Strictly Read-Only Consultation Reference -->
          <aside class="vc-ref-panel" aria-label="Read-Only Consultation Reference">
            <div class="vc-ref-header">
              <div style="display: flex; justify-content: space-between; align-items: center; gap: 0.5rem;">
                <span style="font-size: 0.72rem; font-weight: 800; text-transform: uppercase; letter-spacing: 0.06em; color: #64748b;">Consultation Reference</span>
                <span class="vc-pill vc-pill-readonly">Read-Only</span>
              </div>
              <div style="font-weight: 700; font-size: 1rem; color: #0f172a; margin-top: 0.3rem;" id="ref-appt-title">Appointment #---</div>
              <div class="caption muted" id="ref-customer-pet">Customer · Pet</div>
              <div class="vc-ref-badges" id="ref-badges"></div>
              <div class="caption" style="margin-top: 0.45rem; color: #334155;">
                <strong>Clinician:</strong> <span id="ref-clinician-name">—</span>
              </div>
            </div>

            <div class="vc-amber-notice" id="ref-unfinalized-notice" style="display: none;">
              Clinical visit is not yet finalized — confirm with clinician before settling.
            </div>

            <!-- Section 04: In-Clinic Treatments -->
            <div class="vc-ref-section">
              <h4>Section 04 · In-Clinic Treatments</h4>
              <ul class="vc-ref-list" id="ref-treatments-list">
                <li class="caption muted">No in-clinic treatments recorded.</li>
              </ul>
            </div>

            <!-- Section 05: Diagnostic Tests (Read-Only Checklist) -->
            <div class="vc-ref-section">
              <h4>Section 05 · Diagnostic Tests (Checklist)</h4>
              <ul class="vc-ref-list" id="ref-diagnostics-list">
                <li class="caption muted">No diagnostic tests ordered.</li>
              </ul>
            </div>

            <!-- Section 06: Prescriptions -->
            <div class="vc-ref-section">
              <h4>Section 06 · Prescriptions</h4>
              <ul class="vc-ref-list" id="ref-prescriptions-list">
                <li class="caption muted">No prescriptions recorded.</li>
              </ul>
            </div>
          </aside>

          <!-- RIGHT COLUMN: Hybrid Invoice Builder -->
          <div class="vc-builder-panel">
            <!-- 1. Medical Services Provided (SERVICE) -->
            <section class="vc-builder-card">
              <div class="vc-builder-card-head">
                <h3>1. Medical Services Provided <span class="caption muted">(Catalog Price Locked)</span></h3>
              </div>

              <div class="vc-picker-wrap">
                <input type="text" id="svc-search-input" autocomplete="off"
                       placeholder="Search active Medical Services Catalog (e.g., Consultation, Vaccine, CBC)..."
                       style="width: 100%;"
                       onfocus="openServicePicker()"
                       oninput="filterServicePicker(this.value)">
                <div class="vc-picker-dropdown" id="svc-picker-dropdown"></div>
              </div>

              <div style="overflow-x: auto;">
                <table class="vc-line-table">
                  <thead>
                    <tr>
                      <th>Service Name</th>
                      <th style="width: 72px; text-align: center;">Qty</th>
                      <th style="width: 112px; text-align: right;">Unit Price (₱)</th>
                      <th style="width: 112px; text-align: right;">Line Total</th>
                      <th style="width: 34px;"></th>
                    </tr>
                  </thead>
                  <tbody id="builder-services-tbody">
                    <tr id="builder-services-empty">
                      <td colspan="5" style="text-align: center; color: #94a3b8; padding: 0.75rem;">
                        No medical services added yet. Search the catalog above to add.
                      </td>
                    </tr>
                  </tbody>
                </table>
              </div>
            </section>

            <!-- 2. Medications & Treatments Administered (MEDICATION) -->
            <section class="vc-builder-card">
              <div class="vc-builder-card-head">
                <h3>2. Medications &amp; Treatments Administered <span class="caption muted">(Manual Pricing)</span></h3>
                <button type="button" class="btn secondary btn-sm" onclick="addMedicationRow('', 1, '', true)">
                  + Add Medication / Supply
                </button>
              </div>

              <div style="overflow-x: auto;">
                <table class="vc-line-table">
                  <thead>
                    <tr>
                      <th>Description</th>
                      <th style="width: 72px; text-align: center;">Qty</th>
                      <th style="width: 112px; text-align: right;">Unit Price (₱)</th>
                      <th style="width: 112px; text-align: right;">Line Total</th>
                      <th style="width: 34px;"></th>
                    </tr>
                  </thead>
                  <tbody id="builder-meds-tbody">
                    <tr id="builder-meds-empty">
                      <td colspan="5" style="text-align: center; color: #94a3b8; padding: 0.75rem;">
                        Click <strong>+ Copy to Bill</strong> on the left or <strong>+ Add Medication / Supply</strong> above.
                      </td>
                    </tr>
                  </tbody>
                </table>
              </div>
            </section>

            <!-- 3. Totals & Settlement Footer -->
            <section class="vc-totals-box">
              <div class="vc-total-row">
                <span>Medical Services Subtotal</span>
                <strong id="b-services-subtotal">₱0.00</strong>
              </div>
              <div class="vc-total-row">
                <span>Medications &amp; Treatments Subtotal</span>
                <strong id="b-meds-subtotal">₱0.00</strong>
              </div>
              <div class="vc-total-grand">
                <span>Grand Total</span>
                <span class="vc-grand-val" id="b-grand-total">₱0.00</span>
              </div>

              <!-- Waiver Option (Visible when Grand Total === ₱0.00) -->
              <div class="vc-waiver-box" id="b-waiver-box">
                <label style="display: flex; align-items: center; gap: 0.5rem; cursor: pointer; font-weight: 700; font-size: 0.88rem; color: #92400e;">
                  <input type="checkbox" id="b-waive-checkbox" onchange="updateTotalsAndValidation()">
                  <span>Waive Fee / No Charge Follow-Up</span>
                </label>
                <div id="b-waiver-reason-wrap" style="display: none; margin-top: 0.6rem;">
                  <label for="b-waiver-reason" class="caption" style="display: block; font-weight: 600; color: #92400e; margin-bottom: 0.25rem;">
                    Waiver Reason (Required) *
                  </label>
                  <input type="text" id="b-waiver-reason" maxlength="255"
                         placeholder="e.g., Follow-up suture check — no charge"
                         style="width: 100%;"
                         oninput="updateTotalsAndValidation()">
                </div>
              </div>

              <!-- Payment Controls (Visible when Grand Total > ₱0.00) -->
              <div class="vc-payment-box" id="b-payment-box" style="display: none;">
                <div>
                  <label for="b-payment-method" class="caption" style="display: block; font-weight: 600; margin-bottom: 0.25rem;">
                    Payment Method *
                  </label>
                  <select id="b-payment-method" style="width: 100%; font-weight: 600;">
                    <option value="cash">Cash</option>
                    <option value="gcash">GCash</option>
                    <option value="maya">Maya</option>
                    <option value="other">Other / Card</option>
                  </select>
                </div>
                <div>
                  <label for="b-payment-received" class="caption" style="display: block; font-weight: 600; margin-bottom: 0.25rem;">
                    Payment Received (₱) *
                  </label>
                  <input type="number" id="b-payment-received" step="0.01" min="0" placeholder="0.00"
                         style="width: 100%; font-weight: 700;"
                         oninput="updateTotalsAndValidation()">
                </div>
                <div style="background: #f8fafc; padding: 0.45rem 0.65rem; border-radius: 6px; border: 1px solid #e2e8f0;">
                  <div class="caption muted" style="font-size: 0.7rem; text-transform: uppercase;">Change Due</div>
                  <div id="b-change-display" style="font-weight: 800; font-size: 1rem; color: #059669;">₱0.00</div>
                </div>
              </div>

              <div id="b-validation-msg" class="caption" style="color: #dc2626; font-weight: 600; margin-top: 0.5rem; min-height: 1.1rem;"></div>

              <div style="display: flex; justify-content: space-between; align-items: center; gap: 0.75rem; margin-top: 0.85rem; flex-wrap: wrap;">
                <button type="button" class="btn ghost btn-sm" id="b-save-draft-btn" onclick="saveCurrentDraft()">
                  Save Draft
                </button>
                <div style="display: flex; gap: 0.5rem; align-items: center;">
                  <button type="button" class="btn ghost btn-sm" onclick="closeAddBillingModal()">Cancel</button>
                  <button type="button" class="btn primary btn-sm" id="b-confirm-paid-btn" disabled onclick="confirmAndMarkPaid()">
                    Confirm &amp; Mark Paid
                  </button>
                </div>
              </div>
            </section>
          </div>
        </div>
      </div>
    </div>
  </div>
</dialog>

<!-- ========================================================================= -->
<!-- MODAL: SEPARATED PRINTABLE / VIEWABLE RECEIPT                             -->
<!-- ========================================================================= -->
<dialog class="vc-receipt-modal" id="receipt-modal" aria-labelledby="receipt-modal-title">
  <div id="receipt-printable-area" style="background: #ffffff; padding: 1.5rem 1.75rem; max-height: 90vh; overflow-y: auto;">
    <div style="display: flex; justify-content: space-between; align-items: flex-start; border-bottom: 2px solid #0f172a; padding-bottom: 0.85rem; margin-bottom: 1rem;">
      <div>
        <div style="font-size: 0.72rem; font-weight: 800; text-transform: uppercase; letter-spacing: 0.08em; color: #0e8a75;">PawCariño Veterinary Clinic</div>
        <h2 id="receipt-modal-title" style="margin: 0.15rem 0 0 0; font-size: 1.25rem;">Official Clinic Receipt</h2>
        <div class="caption muted" id="rcpt-invoice-meta">Invoice #--- · Appt #---</div>
      </div>
      <div style="text-align: right;">
        <span class="status ok" id="rcpt-status-badge">PAID</span>
        <div class="caption muted" style="margin-top: 0.35rem;" id="rcpt-timestamp">—</div>
      </div>
    </div>

    <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 0.5rem; font-size: 0.85rem; background: #f8fafc; padding: 0.75rem 0.9rem; border-radius: 8px; border: 1px solid #e2e8f0; margin-bottom: 1rem;">
      <div><strong>Client:</strong> <span id="rcpt-customer">—</span></div>
      <div><strong>Patient(s):</strong> <span id="rcpt-pets">—</span></div>
      <div><strong>Payment Method:</strong> <span id="rcpt-method">—</span></div>
      <div><strong>Processed by:</strong> <span id="rcpt-processed-by">—</span></div>
    </div>

    <!-- Heading 1: Medical Services Provided -->
    <div class="vc-receipt-section-title">1. Medical Services Provided</div>
    <table class="vc-line-table" style="margin-bottom: 0.35rem;">
      <thead>
        <tr>
          <th>Service</th>
          <th style="text-align: center; width: 60px;">Qty</th>
          <th style="text-align: right; width: 100px;">Unit Price</th>
          <th style="text-align: right; width: 105px;">Line Total</th>
        </tr>
      </thead>
      <tbody id="rcpt-services-tbody"></tbody>
    </table>
    <div style="display: flex; justify-content: space-between; font-size: 0.85rem; font-weight: 700; padding: 0.3rem 0.5rem; background: #f8fafc; border-radius: 6px;">
      <span>Services Subtotal</span>
      <span id="rcpt-services-subtotal">₱0.00</span>
    </div>

    <!-- Heading 2: Medications & Treatments Administered -->
    <div class="vc-receipt-section-title">2. Medications &amp; Treatments Administered</div>
    <table class="vc-line-table" style="margin-bottom: 0.35rem;">
      <thead>
        <tr>
          <th>Item / Treatment</th>
          <th style="text-align: center; width: 60px;">Qty</th>
          <th style="text-align: right; width: 100px;">Unit Price</th>
          <th style="text-align: right; width: 105px;">Line Total</th>
        </tr>
      </thead>
      <tbody id="rcpt-meds-tbody"></tbody>
    </table>
    <div style="display: flex; justify-content: space-between; font-size: 0.85rem; font-weight: 700; padding: 0.3rem 0.5rem; background: #f8fafc; border-radius: 6px;">
      <span>Medications Subtotal</span>
      <span id="rcpt-meds-subtotal">₱0.00</span>
    </div>

    <!-- Grand Total & Attribution -->
    <div style="margin-top: 1rem; padding-top: 0.85rem; border-top: 2px solid #0f172a;">
      <div style="display: flex; justify-content: space-between; align-items: baseline; font-size: 1.15rem; font-weight: 800;">
        <span>Grand Total</span>
        <span style="color: #0e8a75; font-size: 1.35rem;" id="rcpt-grand-total">₱0.00</span>
      </div>
      <div id="rcpt-payment-details" style="margin-top: 0.4rem; font-size: 0.82rem; color: #475569; display: flex; justify-content: space-between;">
        <span>Amount Received: <strong id="rcpt-paid-amt">₱0.00</strong></span>
        <span>Change: <strong id="rcpt-change-amt">₱0.00</strong></span>
      </div>
      <div id="rcpt-waiver-note" style="display: none; margin-top: 0.55rem; padding: 0.55rem 0.75rem; background: #fffbeb; border: 1px solid #fcd34d; border-radius: 6px; font-size: 0.82rem; color: #92400e;">
        <strong>Fee Waived:</strong> <span id="rcpt-waiver-reason-text"></span>
      </div>
    </div>

    <div class="no-print" style="display: flex; justify-content: flex-end; gap: 0.5rem; margin-top: 1.25rem; padding-top: 0.85rem; border-top: 1px solid #e5e7eb;">
      <button type="button" class="btn secondary btn-sm" onclick="window.print()">Print Receipt</button>
      <button type="button" class="btn primary btn-sm" onclick="closeReceiptModal()">Done</button>
    </div>
  </div>
</dialog>

<script>
var VC_CSRF_TOKEN = <?= json_encode($csrfToken, JSON_UNESCAPED_SLASHES) ?>;
var VC_MEDICAL_CATALOG = <?= json_encode($catalogServices, JSON_UNESCAPED_SLASHES) ?>;

var currentBillingType = 'walkin';
var currentAppointmentId = 0;
var billingSearchTimer = null;
var billingSearchAbortController = null;
var serviceRows = [];
var medicationRows = [];
var nextRowUid = 1;
var lastPaymentAutofilledTotal = null;
var shouldReloadOnReceiptClose = false;

function formatPeso(val) {
  var num = parseFloat(val);
  if (!isFinite(num)) num = 0;
  return '₱' + num.toLocaleString('en-PH', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
}

function escapeHtml(str) {
  if (str === null || str === undefined) return '';
  return String(str)
    .replace(/&/g, '&amp;')
    .replace(/</g, '&lt;')
    .replace(/>/g, '&gt;')
    .replace(/"/g, '&quot;');
}

function openAddBillingModal() {
  var dlg = document.getElementById('add-billing-modal');
  if (!dlg) return;
  if (typeof dlg.showModal === 'function') {
    if (!dlg.open) dlg.showModal();
  } else {
    dlg.setAttribute('open', '');
  }
  document.body.classList.add('has-modal-open');
  backToBillingSelection();
  runBillingSearchImmediate();
}

function closeAddBillingModal() {
  var dlg = document.getElementById('add-billing-modal');
  if (!dlg) return;
  if (typeof dlg.close === 'function') {
    dlg.close();
  } else {
    dlg.removeAttribute('open');
  }
  document.body.classList.remove('has-modal-open');
}

function backToBillingSelection() {
  currentAppointmentId = 0;
  document.getElementById('billing-step-2').style.display = 'none';
  document.getElementById('billing-step-1').style.display = 'block';
  document.getElementById('b-change-appt-btn').style.display = 'none';
  document.getElementById('b-header-subtitle').textContent = 'Select an unpaid appointment to build and settle its invoice.';
  hideFeedback();
}

function toggleBillingType(type) {
  currentBillingType = type;
  var label = document.getElementById('billing-search-label');
  var input = document.getElementById('billing-search-input');
  if (type === 'walkin') {
    label.textContent = 'Search Walk-in by Customer Name or Appt #';
    input.placeholder = 'Enter customer name or Appt #...';
  } else {
    label.textContent = 'Search Reserved Booking by Customer Name, #ID, or Appt #';
    input.placeholder = 'Search by name, #CustomerID, or Appt #...';
  }
  runBillingSearchImmediate();
}

function handleBillingSearchInput(val) {
  clearTimeout(billingSearchTimer);
  var spinner = document.getElementById('billing-search-spinner');
  if (spinner) spinner.style.display = 'inline';
  billingSearchTimer = setTimeout(function() {
    performBillingSearch(val);
  }, 200);
}

function runBillingSearchImmediate() {
  var val = (document.getElementById('billing-search-input') || {}).value || '';
  performBillingSearch(val);
}

function performBillingSearch(query) {
  var container = document.getElementById('billing-results-container');
  var spinner = document.getElementById('billing-search-spinner');

  if (billingSearchAbortController) {
    billingSearchAbortController.abort();
  }
  billingSearchAbortController = new AbortController();

  var url = '/vetclinic/receptionist/billing/search-appointments?type='
    + encodeURIComponent(currentBillingType)
    + '&q=' + encodeURIComponent(query.trim());

  fetch(url, { signal: billingSearchAbortController.signal })
    .then(function(res) { return res.json(); })
    .then(function(data) {
      if (spinner) spinner.style.display = 'none';
      if (!data.ok || !data.appointments || data.appointments.length === 0) {
        container.innerHTML = '<div style="padding: 2rem 1rem; text-align: center; color: #94a3b8; font-size: 0.9rem;">No unpaid appointments found for this search.</div>';
        return;
      }

      var html = '';
      data.appointments.forEach(function(item) {
        var apptId = item.appointment_id;
        html += '<div style="display: flex; justify-content: space-between; align-items: center; padding: 0.75rem; background: #fff; border: 1px solid #e2e8f0; border-radius: 8px; cursor: pointer;" onclick="loadAppointmentForBilling(' + apptId + ')">'
          + '<div>'
          + '<div style="font-weight: 700; color: #0f172a; font-size: 0.94rem;">#' + apptId + ' · ' + escapeHtml(item.customer_display_name) + '</div>'
          + '<div class="caption muted" style="margin-top: 0.15rem;">🐾 ' + escapeHtml(item.pets_summary) + ' · ' + escapeHtml(item.formatted_date || item.preferred_date) + '</div>'
          + '</div>'
          + '<div style="text-align: right;">'
          + '<div style="font-weight: 800; color: #0e8a75;">' + formatPeso(item.total_amount || 0) + '</div>'
          + '<button type="button" class="btn primary btn-sm" style="margin-top: 0.25rem; font-size: 0.78rem; padding: 0.2rem 0.6rem;">Open Builder &rarr;</button>'
          + '</div>'
          + '</div>';
      });
      container.innerHTML = html;
    })
    .catch(function(err) {
      if (err.name === 'AbortError') return;
      if (spinner) spinner.style.display = 'none';
      container.innerHTML = '<div style="padding: 1.5rem; text-align: center; color: #dc2626; font-size: 0.85rem;">Failed to load appointments. Please retry.</div>';
    });
}

function startBillingForAppointment(apptId) {
  openAddBillingModal();
  loadAppointmentForBilling(apptId);
}

function loadAppointmentForBilling(apptId) {
  hideFeedback();
  fetch('/vetclinic/receptionist/billing/appointments/' + apptId)
    .then(function(res) { return res.json(); })
    .then(function(data) {
      if (!data.ok) {
        alert(data.error || 'Failed to load appointment billing workspace.');
        return;
      }
      if (data.already_paid && data.receipt) {
        closeAddBillingModal();
        showReceiptModal(data.receipt, false);
        return;
      }
      if (Array.isArray(data.medical_services)) {
        VC_MEDICAL_CATALOG = data.medical_services;
      }
      populateBuilderWorkspace(data.appointment, data.consultation_reference, data.invoice);
    })
    .catch(function() {
      alert('Network error loading appointment billing details.');
    });
}

function populateBuilderWorkspace(appt, ref, inv) {
  currentAppointmentId = parseInt(appt.appointment_id, 10);
  serviceRows = [];
  medicationRows = [];
  lastPaymentAutofilledTotal = null;

  document.getElementById('b-header-subtitle').textContent =
    'Appointment #' + currentAppointmentId + ' · ' + appt.customer_display_name + ' (' + appt.pets_summary + ')';
  document.getElementById('b-change-appt-btn').style.display = 'inline-flex';

  // Left Column: Read-Only Consultation Reference
  document.getElementById('ref-appt-title').textContent =
    'Appointment #' + currentAppointmentId + ' — ' + (appt.formatted_date || appt.preferred_date);
  document.getElementById('ref-customer-pet').textContent =
    appt.customer_display_name + ' · 🐾 ' + appt.pets_summary;

  var badgesHtml = '';
  var vStatus = (ref && ref.visit_status) ? ref.visit_status : 'NONE';
  var isFinalized = vStatus === 'FINALIZED';
  badgesHtml += '<span class="vc-pill ' + (isFinalized ? 'vc-pill-finalized' : 'vc-pill-open') + '">'
    + escapeHtml(ref && ref.visit_status_label ? ref.visit_status_label : 'No Visit') + '</span>';

  var isNurseLed = ref && ref.care_track === 'NURSE_LED_PROCEDURE';
  badgesHtml += '<span class="vc-pill ' + (isNurseLed ? 'vc-pill-track-nurse' : 'vc-pill-track-std') + '">'
    + escapeHtml(ref && ref.care_track_label ? ref.care_track_label : 'Standard Consultation') + '</span>';
  document.getElementById('ref-badges').innerHTML = badgesHtml;

  var clinName = (ref && ref.clinician_name) ? ref.clinician_name : 'Unassigned';
  var clinRole = (ref && ref.clinician_role) ? ' (' + ref.clinician_role + ')' : '';
  document.getElementById('ref-clinician-name').textContent = clinName + clinRole;

  var unfinNotice = document.getElementById('ref-unfinalized-notice');
  unfinNotice.style.display = (!ref || ref.is_unfinalized) ? 'block' : 'none';

  // Section 04: In-Clinic Treatments
  var trList = document.getElementById('ref-treatments-list');
  var treatments = (ref && Array.isArray(ref.treatments)) ? ref.treatments : [];
  if (treatments.length === 0) {
    trList.innerHTML = '<li class="caption muted">No in-clinic treatments recorded.</li>';
  } else {
    trList.innerHTML = '';
    treatments.forEach(function(tr) {
      var li = document.createElement('li');
      li.className = 'vc-ref-item';
      var detailSub = [tr.dosage_or_details, tr.route].filter(Boolean).join(' · ');
      li.innerHTML = '<div style="min-width: 0;">'
        + '<div style="font-weight: 600; color: #0f172a;">' + escapeHtml(tr.treatment_name) + '</div>'
        + (detailSub ? '<div class="caption muted">' + escapeHtml(detailSub) + '</div>' : '')
        + '</div>';
      var btn = document.createElement('button');
      btn.type = 'button';
      btn.className = 'vc-copy-btn';
      btn.textContent = '+ Copy to Bill';
      btn.addEventListener('click', function() {
        addMedicationRow(tr.copy_label || tr.treatment_name, 1, '', true);
      });
      li.appendChild(btn);
      trList.appendChild(li);
    });
  }

  // Section 05: Diagnostic Tests (Read-Only Checklist)
  var dgList = document.getElementById('ref-diagnostics-list');
  var diagnostics = (ref && Array.isArray(ref.diagnostics)) ? ref.diagnostics : [];
  if (diagnostics.length === 0) {
    dgList.innerHTML = '<li class="caption muted">No diagnostic tests ordered.</li>';
  } else {
    dgList.innerHTML = '';
    diagnostics.forEach(function(dg) {
      var li = document.createElement('li');
      li.className = 'vc-ref-item';
      var locTag = dg.testing_location === 'EXTERNAL_REFERRAL' ? 'External Referral' : 'In-House';
      li.innerHTML = '<div style="min-width: 0;">'
        + '<div style="font-weight: 600; color: #0f172a;">☑ ' + escapeHtml(dg.test_name) + '</div>'
        + '<div class="caption muted">' + escapeHtml(locTag) + ' · ' + escapeHtml(dg.status) + '</div>'
        + '</div>';
      dgList.appendChild(li);
    });
  }

  // Section 06: Prescriptions
  var rxList = document.getElementById('ref-prescriptions-list');
  var prescriptions = (ref && Array.isArray(ref.prescriptions)) ? ref.prescriptions : [];
  if (prescriptions.length === 0) {
    rxList.innerHTML = '<li class="caption muted">No prescriptions recorded.</li>';
  } else {
    rxList.innerHTML = '';
    prescriptions.forEach(function(rx) {
      var li = document.createElement('li');
      li.className = 'vc-ref-item';
      var rxMeta = [rx.strength, rx.quantity, rx.duration].filter(Boolean).join(' · ');
      li.innerHTML = '<div style="min-width: 0;">'
        + '<div style="font-weight: 600; color: #0f172a;">' + escapeHtml(rx.medication_name) + '</div>'
        + (rxMeta ? '<div class="caption muted">' + escapeHtml(rxMeta) + '</div>' : '')
        + '</div>';
      var btn = document.createElement('button');
      btn.type = 'button';
      btn.className = 'vc-copy-btn';
      btn.textContent = '+ Copy to Bill';
      btn.addEventListener('click', function() {
        addMedicationRow(rx.copy_label || rx.medication_name, 1, '', true);
      });
      li.appendChild(btn);
      rxList.appendChild(li);
    });
  }

  // Right Column: Hydrate existing draft items if any
  if (inv && Array.isArray(inv.service_items)) {
    inv.service_items.forEach(function(it) {
      serviceRows.push({
        uid: nextRowUid++,
        service_id: parseInt(it.service_id, 10),
        description: it.description,
        quantity: parseInt(it.quantity, 10) || 1,
        unit_price: parseFloat(it.unit_price) || 0
      });
    });
  }
  if (inv && Array.isArray(inv.medication_items)) {
    inv.medication_items.forEach(function(it) {
      medicationRows.push({
        uid: nextRowUid++,
        description: it.description,
        quantity: parseInt(it.quantity, 10) || 1,
        unit_price: it.unit_price !== null && it.unit_price !== undefined ? String(parseFloat(it.unit_price).toFixed(2)) : ''
      });
    });
  }

  document.getElementById('svc-search-input').value = '';
  document.getElementById('b-waive-checkbox').checked = false;
  document.getElementById('b-waiver-reason').value = '';
  document.getElementById('b-payment-method').value = 'cash';
  document.getElementById('b-payment-received').value = '';

  renderServiceRows();
  renderMedicationRows();
  updateTotalsAndValidation();

  document.getElementById('billing-step-1').style.display = 'none';
  document.getElementById('billing-step-2').style.display = 'block';
}

// =========================================================================
// Searchable Medical Services Catalog Picker
// =========================================================================
function openServicePicker() {
  filterServicePicker(document.getElementById('svc-search-input').value || '');
}

function filterServicePicker(query) {
  var dd = document.getElementById('svc-picker-dropdown');
  var q = String(query || '').trim().toLowerCase();
  var matches = VC_MEDICAL_CATALOG.filter(function(s) {
    return q === '' || s.service_name.toLowerCase().indexOf(q) !== -1;
  });

  if (matches.length === 0) {
    dd.innerHTML = '<div style="padding: 0.7rem 0.85rem; color: #94a3b8; font-size: 0.83rem;">No matching active medical services found.</div>';
  } else {
    dd.innerHTML = '';
    matches.forEach(function(svc) {
      var btn = document.createElement('button');
      btn.type = 'button';
      btn.className = 'vc-picker-option';
      btn.innerHTML = '<span><strong>' + escapeHtml(svc.service_name) + '</strong></span>'
        + '<span style="font-weight: 700; color: #0e8a75; white-space: nowrap;">' + formatPeso(svc.base_price) + '</span>';
      btn.addEventListener('click', function() {
        addServiceRow(svc);
        dd.style.display = 'none';
        document.getElementById('svc-search-input').value = '';
      });
      dd.appendChild(btn);
    });
  }
  dd.style.display = 'block';
}

document.addEventListener('click', function(e) {
  var wrap = document.querySelector('.vc-picker-wrap');
  var dd = document.getElementById('svc-picker-dropdown');
  if (wrap && dd && !wrap.contains(e.target)) {
    dd.style.display = 'none';
  }
});

function addServiceRow(svc) {
  // If same service already added, increment qty for convenience
  for (var i = 0; i < serviceRows.length; i++) {
    if (serviceRows[i].service_id === svc.service_id) {
      serviceRows[i].quantity += 1;
      renderServiceRows();
      updateTotalsAndValidation();
      return;
    }
  }
  serviceRows.push({
    uid: nextRowUid++,
    service_id: parseInt(svc.service_id, 10),
    description: svc.service_name,
    quantity: 1,
    unit_price: parseFloat(svc.base_price) || 0
  });
  renderServiceRows();
  updateTotalsAndValidation();
}

function renderServiceRows() {
  var tbody = document.getElementById('builder-services-tbody');
  tbody.innerHTML = '';
  if (serviceRows.length === 0) {
    tbody.innerHTML = '<tr><td colspan="5" style="text-align: center; color: #94a3b8; padding: 0.75rem;">No medical services added yet. Search the catalog above to add.</td></tr>';
    return;
  }

  serviceRows.forEach(function(row) {
    var lineTotal = (parseInt(row.quantity, 10) || 0) * (parseFloat(row.unit_price) || 0);
    var tr = document.createElement('tr');
    tr.innerHTML = '<td style="font-weight: 600; color: #0f172a;">' + escapeHtml(row.description) + '</td>'
      + '<td><input type="number" min="1" step="1" value="' + row.quantity + '" style="text-align: center;" onchange="updateServiceQty(' + row.uid + ', this.value)" oninput="updateServiceQty(' + row.uid + ', this.value)"></td>'
      + '<td><input type="number" readonly tabindex="-1" value="' + row.unit_price.toFixed(2) + '" style="text-align: right;"></td>'
      + '<td style="text-align: right; font-weight: 700; color: #0f172a;" id="svc-lt-' + row.uid + '">' + formatPeso(lineTotal) + '</td>'
      + '<td style="text-align: center;"><button type="button" class="vc-remove-btn" title="Remove" onclick="removeServiceRow(' + row.uid + ')">×</button></td>';
    tbody.appendChild(tr);
  });
}

function updateServiceQty(uid, val) {
  var qty = parseInt(val, 10);
  if (isNaN(qty) || qty < 1) qty = 1;
  for (var i = 0; i < serviceRows.length; i++) {
    if (serviceRows[i].uid === uid) {
      serviceRows[i].quantity = qty;
      var cell = document.getElementById('svc-lt-' + uid);
      if (cell) cell.textContent = formatPeso(qty * serviceRows[i].unit_price);
      break;
    }
  }
  updateTotalsAndValidation();
}

function removeServiceRow(uid) {
  serviceRows = serviceRows.filter(function(r) { return r.uid !== uid; });
  renderServiceRows();
  updateTotalsAndValidation();
}

// =========================================================================
// Medications & Treatments Administered (MEDICATION)
// =========================================================================
function addMedicationRow(description, qty, unitPrice, focusPrice) {
  var uid = nextRowUid++;
  medicationRows.push({
    uid: uid,
    description: description || '',
    quantity: parseInt(qty, 10) || 1,
    unit_price: unitPrice !== undefined && unitPrice !== null ? String(unitPrice) : ''
  });
  renderMedicationRows();
  updateTotalsAndValidation();

  setTimeout(function() {
    if (focusPrice && description) {
      var priceEl = document.getElementById('med-price-' + uid);
      if (priceEl) { priceEl.focus(); priceEl.select(); }
    } else {
      var descEl = document.getElementById('med-desc-' + uid);
      if (descEl) { descEl.focus(); }
    }
  }, 20);
}

function renderMedicationRows() {
  var tbody = document.getElementById('builder-meds-tbody');
  tbody.innerHTML = '';
  if (medicationRows.length === 0) {
    tbody.innerHTML = '<tr><td colspan="5" style="text-align: center; color: #94a3b8; padding: 0.75rem;">Click <strong>+ Copy to Bill</strong> on the left or <strong>+ Add Medication / Supply</strong> above.</td></tr>';
    return;
  }

  medicationRows.forEach(function(row) {
    var qty = parseInt(row.quantity, 10) || 0;
    var price = parseFloat(row.unit_price);
    var lineTotal = (isFinite(price) && price >= 0) ? qty * price : 0;

    var tr = document.createElement('tr');
    tr.innerHTML = '<td><input type="text" id="med-desc-' + row.uid + '" maxlength="255" placeholder="Medication or supply name..." value="' + escapeHtml(row.description) + '" oninput="updateMedField(' + row.uid + ', \'description\', this.value)"></td>'
      + '<td><input type="number" min="1" step="1" value="' + row.quantity + '" style="text-align: center;" oninput="updateMedField(' + row.uid + ', \'quantity\', this.value)"></td>'
      + '<td><input type="number" id="med-price-' + row.uid + '" min="0" step="0.01" placeholder="0.00" value="' + escapeHtml(row.unit_price) + '" style="text-align: right;" oninput="updateMedField(' + row.uid + ', \'unit_price\', this.value)"></td>'
      + '<td style="text-align: right; font-weight: 700; color: #0f172a;" id="med-lt-' + row.uid + '">' + formatPeso(lineTotal) + '</td>'
      + '<td style="text-align: center;"><button type="button" class="vc-remove-btn" title="Remove" onclick="removeMedRow(' + row.uid + ')">×</button></td>';
    tbody.appendChild(tr);
  });
}

function updateMedField(uid, field, val) {
  for (var i = 0; i < medicationRows.length; i++) {
    if (medicationRows[i].uid === uid) {
      if (field === 'quantity') {
        var q = parseInt(val, 10);
        medicationRows[i].quantity = (!isNaN(q) && q >= 1) ? q : 1;
      } else {
        medicationRows[i][field] = val;
      }
      var qty = parseInt(medicationRows[i].quantity, 10) || 0;
      var price = parseFloat(medicationRows[i].unit_price);
      var lt = (isFinite(price) && price >= 0) ? qty * price : 0;
      var cell = document.getElementById('med-lt-' + uid);
      if (cell) cell.textContent = formatPeso(lt);
      break;
    }
  }
  updateTotalsAndValidation();
}

function removeMedRow(uid) {
  medicationRows = medicationRows.filter(function(r) { return r.uid !== uid; });
  renderMedicationRows();
  updateTotalsAndValidation();
}

// =========================================================================
// Live Totals, Waiver Visibility & Validation
// =========================================================================
function computeTotals() {
  var svcSub = 0;
  serviceRows.forEach(function(r) {
    svcSub += (parseInt(r.quantity, 10) || 0) * (parseFloat(r.unit_price) || 0);
  });
  var medSub = 0;
  medicationRows.forEach(function(r) {
    var p = parseFloat(r.unit_price);
    if (isFinite(p) && p >= 0) {
      medSub += (parseInt(r.quantity, 10) || 0) * p;
    }
  });
  svcSub = Math.round(svcSub * 100) / 100;
  medSub = Math.round(medSub * 100) / 100;
  var grand = Math.round((svcSub + medSub) * 100) / 100;
  return { services: svcSub, medications: medSub, grand: grand };
}

function updateTotalsAndValidation() {
  var totals = computeTotals();
  document.getElementById('b-services-subtotal').textContent = formatPeso(totals.services);
  document.getElementById('b-meds-subtotal').textContent = formatPeso(totals.medications);
  document.getElementById('b-grand-total').textContent = formatPeso(totals.grand);

  var waiverBox = document.getElementById('b-waiver-box');
  var waiverCb = document.getElementById('b-waive-checkbox');
  var waiverReasonWrap = document.getElementById('b-waiver-reason-wrap');
  var waiverReasonInput = document.getElementById('b-waiver-reason');
  var payBox = document.getElementById('b-payment-box');
  var payRecInput = document.getElementById('b-payment-received');
  var changeEl = document.getElementById('b-change-display');
  var valMsg = document.getElementById('b-validation-msg');
  var confirmBtn = document.getElementById('b-confirm-paid-btn');

  // Check medication row completeness
  var medError = '';
  for (var i = 0; i < medicationRows.length; i++) {
    var mr = medicationRows[i];
    if (String(mr.description || '').trim() === '') {
      medError = 'Please enter a description for every medication/treatment row.';
      break;
    }
    if (String(mr.unit_price).trim() === '' || isNaN(parseFloat(mr.unit_price)) || parseFloat(mr.unit_price) < 0) {
      medError = 'Please enter a valid Unit Price (≥ ₱0.00) for "' + mr.description.trim() + '".';
      break;
    }
  }

  if (totals.grand <= 0) {
    waiverBox.style.display = 'block';
    payBox.style.display = 'none';
    waiverReasonWrap.style.display = waiverCb.checked ? 'block' : 'none';
    lastPaymentAutofilledTotal = null;

    var reasonVal = String(waiverReasonInput.value || '').trim();
    if (medError !== '') {
      valMsg.textContent = medError;
      confirmBtn.disabled = true;
    } else if (!waiverCb.checked) {
      valMsg.textContent = 'Add billable items or check "Waive Fee / No Charge Follow-Up" to settle a ₱0.00 invoice.';
      confirmBtn.disabled = true;
    } else if (reasonVal === '') {
      valMsg.textContent = 'Please enter a waiver reason before marking this ₱0.00 invoice as paid.';
      confirmBtn.disabled = true;
    } else {
      valMsg.textContent = '';
      confirmBtn.disabled = false;
    }
  } else {
    waiverBox.style.display = 'none';
    waiverCb.checked = false;
    payBox.style.display = 'grid';

    // Convenience: auto-populate exact total when transitioning from 0 or matching previous auto-fill
    var currentRecStr = String(payRecInput.value || '').trim();
    if (currentRecStr === '' || (lastPaymentAutofilledTotal !== null && parseFloat(currentRecStr) === lastPaymentAutofilledTotal)) {
      payRecInput.value = totals.grand.toFixed(2);
      lastPaymentAutofilledTotal = totals.grand;
    }

    var recVal = parseFloat(payRecInput.value);
    if (!isFinite(recVal)) recVal = 0;
    var change = Math.round((recVal - totals.grand) * 100) / 100;

    if (medError !== '') {
      valMsg.textContent = medError;
      confirmBtn.disabled = true;
    } else if (recVal < totals.grand) {
      changeEl.textContent = '₱0.00';
      changeEl.style.color = '#dc2626';
      valMsg.textContent = 'Payment Received is less than Grand Total (' + formatPeso(totals.grand) + ').';
      confirmBtn.disabled = true;
    } else {
      changeEl.textContent = formatPeso(change);
      changeEl.style.color = '#059669';
      valMsg.textContent = '';
      confirmBtn.disabled = false;
    }
  }
}

function buildItemsPayload() {
  var items = [];
  serviceRows.forEach(function(r) {
    items.push({
      item_type: 'SERVICE',
      service_id: r.service_id,
      quantity: parseInt(r.quantity, 10) || 1
    });
  });
  medicationRows.forEach(function(r) {
    items.push({
      item_type: 'MEDICATION',
      description: String(r.description || '').trim(),
      quantity: parseInt(r.quantity, 10) || 1,
      unit_price: parseFloat(r.unit_price)
    });
  });
  return items;
}

function showFeedback(isSuccess, message) {
  var el = document.getElementById('b-feedback-banner');
  el.style.display = 'block';
  el.style.background = isSuccess ? '#ecfdf5' : '#fef2f2';
  el.style.border = isSuccess ? '1px solid #6ee7b7' : '1px solid #fca5a5';
  el.style.color = isSuccess ? '#065f46' : '#991b1b';
  el.textContent = message;
}

function hideFeedback() {
  var el = document.getElementById('b-feedback-banner');
  if (el) el.style.display = 'none';
}

function saveCurrentDraft() {
  if (!currentAppointmentId) return;
  hideFeedback();
  var btn = document.getElementById('b-save-draft-btn');
  btn.disabled = true;

  var formData = new URLSearchParams();
  formData.append('csrf_token', VC_CSRF_TOKEN);
  formData.append('items', JSON.stringify(buildItemsPayload()));

  fetch('/vetclinic/receptionist/billing/appointments/' + currentAppointmentId + '/draft', {
    method: 'POST',
    headers: {
      'Accept': 'application/json',
      'X-Requested-With': 'XMLHttpRequest',
      'Content-Type': 'application/x-www-form-urlencoded;charset=UTF-8'
    },
    body: formData.toString()
  })
    .then(function(res) { return res.json().then(function(d) { return { status: res.status, data: d }; }); })
    .then(function(resp) {
      btn.disabled = false;
      if (!resp.data.ok) {
        showFeedback(false, resp.data.error || 'Could not save draft invoice.');
        return;
      }
      showFeedback(true, 'Draft invoice saved (Grand Total: ' + formatPeso(resp.data.invoice.total_amount) + ').');
    })
    .catch(function() {
      btn.disabled = false;
      showFeedback(false, 'Network error saving draft invoice.');
    });
}

function confirmAndMarkPaid() {
  if (!currentAppointmentId) return;
  hideFeedback();
  var btn = document.getElementById('b-confirm-paid-btn');
  btn.disabled = true;

  var totals = computeTotals();
  var formData = new URLSearchParams();
  formData.append('csrf_token', VC_CSRF_TOKEN);
  formData.append('appointment_id', String(currentAppointmentId));
  formData.append('items', JSON.stringify(buildItemsPayload()));

  if (totals.grand <= 0) {
    formData.append('is_waived', document.getElementById('b-waive-checkbox').checked ? '1' : '0');
    formData.append('waiver_reason', String(document.getElementById('b-waiver-reason').value || '').trim());
    formData.append('payment_method', 'waived');
    formData.append('payment_received', '0');
  } else {
    formData.append('is_waived', '0');
    formData.append('waiver_reason', '');
    formData.append('payment_method', document.getElementById('b-payment-method').value);
    formData.append('payment_received', String(document.getElementById('b-payment-received').value || '0'));
  }

  fetch('/vetclinic/receptionist/billing/settle', {
    method: 'POST',
    headers: {
      'Accept': 'application/json',
      'X-Requested-With': 'XMLHttpRequest',
      'Content-Type': 'application/x-www-form-urlencoded;charset=UTF-8'
    },
    body: formData.toString()
  })
    .then(function(res) { return res.json().then(function(d) { return { status: res.status, data: d }; }); })
    .then(function(resp) {
      if (!resp.data.ok) {
        btn.disabled = false;
        showFeedback(false, resp.data.error || 'Could not settle invoice.');
        updateTotalsAndValidation();
        return;
      }
      closeAddBillingModal();
      if (resp.data.receipt) {
        showReceiptModal(resp.data.receipt, true);
      } else {
        window.location.reload();
      }
    })
    .catch(function() {
      btn.disabled = false;
      showFeedback(false, 'Network error settling invoice.');
      updateTotalsAndValidation();
    });
}

// =========================================================================
// Separated Printable / Viewable Receipt Modal
// =========================================================================
function openReceiptForAppointment(apptId) {
  fetch('/vetclinic/receptionist/billing/appointments/' + apptId + '/receipt')
    .then(function(res) { return res.json(); })
    .then(function(data) {
      if (!data.ok || !data.receipt) {
        alert(data.error || 'Could not load receipt.');
        return;
      }
      showReceiptModal(data.receipt, false);
    })
    .catch(function() {
      alert('Network error loading receipt.');
    });
}

function showReceiptModal(rcpt, reloadOnClose) {
  shouldReloadOnReceiptClose = !!reloadOnClose;

  document.getElementById('rcpt-invoice-meta').textContent =
    rcpt.invoice_number + ' · Appointment #' + rcpt.appointment_id;
  document.getElementById('rcpt-status-badge').textContent = rcpt.is_waived ? 'WAIVED · PAID' : rcpt.invoice_status;
  document.getElementById('rcpt-status-badge').className = 'status ' + (rcpt.is_waived ? 'warn' : 'ok');
  document.getElementById('rcpt-timestamp').textContent = rcpt.settled_at_manila || '';
  document.getElementById('rcpt-customer').textContent = rcpt.customer_name || '—';
  document.getElementById('rcpt-pets').textContent = rcpt.pets_summary || '—';
  document.getElementById('rcpt-method').textContent = rcpt.payment_method || '—';
  document.getElementById('rcpt-processed-by').textContent = rcpt.processed_by || '—';

  var svcTbody = document.getElementById('rcpt-services-tbody');
  var svcItems = Array.isArray(rcpt.service_items) ? rcpt.service_items : [];
  if (svcItems.length === 0) {
    svcTbody.innerHTML = '<tr><td colspan="4" style="text-align: center; color: #94a3b8; padding: 0.5rem;">None</td></tr>';
  } else {
    svcTbody.innerHTML = svcItems.map(function(it) {
      return '<tr>'
        + '<td>' + escapeHtml(it.description) + '</td>'
        + '<td style="text-align: center;">' + it.quantity + '</td>'
        + '<td style="text-align: right;">' + formatPeso(it.unit_price) + '</td>'
        + '<td style="text-align: right; font-weight: 700;">' + formatPeso(it.line_total) + '</td>'
        + '</tr>';
    }).join('');
  }
  document.getElementById('rcpt-services-subtotal').textContent = formatPeso(rcpt.services_subtotal);

  var medTbody = document.getElementById('rcpt-meds-tbody');
  var medItems = Array.isArray(rcpt.medication_items) ? rcpt.medication_items : [];
  if (medItems.length === 0) {
    medTbody.innerHTML = '<tr><td colspan="4" style="text-align: center; color: #94a3b8; padding: 0.5rem;">None</td></tr>';
  } else {
    medTbody.innerHTML = medItems.map(function(it) {
      return '<tr>'
        + '<td>' + escapeHtml(it.description) + '</td>'
        + '<td style="text-align: center;">' + it.quantity + '</td>'
        + '<td style="text-align: right;">' + formatPeso(it.unit_price) + '</td>'
        + '<td style="text-align: right; font-weight: 700;">' + formatPeso(it.line_total) + '</td>'
        + '</tr>';
    }).join('');
  }
  document.getElementById('rcpt-meds-subtotal').textContent = formatPeso(rcpt.medications_subtotal);

  document.getElementById('rcpt-grand-total').textContent = formatPeso(rcpt.total_amount);

  var payDetails = document.getElementById('rcpt-payment-details');
  var waiverNote = document.getElementById('rcpt-waiver-note');
  if (rcpt.is_waived) {
    payDetails.style.display = 'none';
    waiverNote.style.display = 'block';
    document.getElementById('rcpt-waiver-reason-text').textContent = rcpt.waiver_reason || 'No charge follow-up';
  } else {
    payDetails.style.display = 'flex';
    waiverNote.style.display = 'none';
    document.getElementById('rcpt-paid-amt').textContent = formatPeso(rcpt.payment_received);
    document.getElementById('rcpt-change-amt').textContent = formatPeso(rcpt.change_due);
  }

  var dlg = document.getElementById('receipt-modal');
  if (typeof dlg.showModal === 'function') {
    if (!dlg.open) dlg.showModal();
  } else {
    dlg.setAttribute('open', '');
  }
  document.body.classList.add('has-modal-open');
}

function closeReceiptModal() {
  var dlg = document.getElementById('receipt-modal');
  if (dlg) {
    if (typeof dlg.close === 'function') dlg.close();
    else dlg.removeAttribute('open');
  }
  document.body.classList.remove('has-modal-open');
  if (shouldReloadOnReceiptClose) {
    shouldReloadOnReceiptClose = false;
    window.location.reload();
  }
}
</script>
