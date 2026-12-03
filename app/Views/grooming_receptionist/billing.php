<?php
$title = $title ?? 'Billing · Grooming Services Receptionist';
$ongoing = $ongoingAppointments ?? [];
$completed = $recentlyCompleted ?? [];
?>

<style>
  .gr-billing-head {
    display: flex;
    justify-content: space-between;
    align-items: flex-start;
    flex-wrap: wrap;
    gap: 1rem;
    margin-bottom: 1.5rem;
  }
  .gr-billing-section {
    padding: 1.5rem;
    margin-bottom: 1.5rem;
  }
  .gr-billing-section-head {
    display: flex;
    justify-content: space-between;
    align-items: baseline;
    flex-wrap: wrap;
    gap: 0.75rem;
    margin-bottom: 1.1rem;
  }
  .gr-billing-table-wrap {
    overflow-x: auto;
    width: 100%;
    border: 1px solid var(--line, #e5e7eb);
    border-radius: var(--radius-md, 10px);
  }
  .gr-billing-table {
    width: 100%;
    border-collapse: collapse;
    margin: 0;
  }
  .gr-billing-table thead th {
    padding: 0.7rem 0.95rem;
    font-size: 0.74rem;
    font-weight: 700;
    letter-spacing: 0.04em;
    text-transform: uppercase;
    color: var(--muted, #6b7280);
    background: var(--surface-alt, #f9fafb);
    border-bottom: 1px solid var(--line, #e5e7eb);
    text-align: left;
    white-space: nowrap;
  }
  .gr-billing-table tbody td {
    padding: 0.85rem 0.95rem;
    border-bottom: 1px solid var(--line, #f1f5f9);
    vertical-align: middle;
  }
  .gr-billing-table tbody tr:last-child td {
    border-bottom: none;
  }
  .gr-billing-actions {
    display: flex;
    justify-content: flex-end;
    align-items: center;
    gap: 0.45rem;
    flex-wrap: wrap;
  }

  /* Process Bill Modal — Spacious, Scroll-Safe, Responsive */
  dialog#add-billing-modal.gr-bill-dialog {
    width: min(94vw, 860px);
    max-width: 860px;
    max-height: 92vh;
    padding: 0;
    border: 1px solid var(--line-strong, #d1d5db);
    border-radius: var(--radius-lg, 16px);
    background: var(--surface, #ffffff);
    color: var(--ink, #111827);
    overflow: hidden;
  }
  .gr-bill-shell {
    display: flex;
    flex-direction: column;
    max-height: 92vh;
    width: 100%;
  }
  .gr-bill-modal-head {
    display: flex;
    justify-content: space-between;
    align-items: flex-start;
    gap: 1rem;
    padding: 1.25rem 1.5rem 1rem 1.5rem;
    border-bottom: 1px solid var(--line, #e5e7eb);
    background: var(--surface, #ffffff);
    flex-shrink: 0;
  }
  .gr-bill-modal-body {
    padding: 1.35rem 1.5rem;
    overflow-y: auto;
    flex: 1 1 auto;
  }
  .gr-bill-modal-foot {
    display: flex;
    justify-content: space-between;
    align-items: center;
    flex-wrap: wrap;
    gap: 0.75rem;
    padding: 1rem 1.5rem;
    border-top: 1px solid var(--line, #e5e7eb);
    background: var(--surface-alt, #f9fafb);
    flex-shrink: 0;
  }

  /* Step 1 Search List */
  .gr-bill-type-toggle {
    display: flex;
    gap: 0.75rem;
    flex-wrap: wrap;
    margin-bottom: 1.1rem;
  }
  .gr-bill-type-pill {
    display: inline-flex;
    align-items: center;
    gap: 0.45rem;
    padding: 0.5rem 0.9rem;
    border-radius: 999px;
    border: 1px solid var(--line-strong, #d1d5db);
    background: var(--surface-alt, #f9fafb);
    cursor: pointer;
    font-size: 0.9rem;
    font-weight: 600;
  }
  .gr-bill-search-results {
    min-height: 190px;
    max-height: 320px;
    overflow-y: auto;
    display: flex;
    flex-direction: column;
    gap: 0.6rem;
    padding: 0.65rem;
    border: 1px solid var(--line, #e5e7eb);
    border-radius: var(--radius-md, 10px);
    background: var(--surface-alt, #f9fafb);
  }
  .gr-bill-result-card {
    background: var(--surface, #ffffff);
    border: 1px solid var(--line, #e5e7eb);
    border-radius: 10px;
    padding: 0.85rem 1rem;
    display: flex;
    justify-content: space-between;
    align-items: center;
    gap: 1rem;
    flex-wrap: wrap;
  }

  /* Step 2 Summary Bar */
  .gr-bill-appt-banner {
    display: flex;
    justify-content: space-between;
    align-items: flex-start;
    flex-wrap: wrap;
    gap: 0.85rem;
    padding: 1rem 1.15rem;
    border-radius: 12px;
    background: var(--surface-alt, #f9fafb);
    border: 1px solid var(--line, #e5e7eb);
    margin-bottom: 1.25rem;
  }

  /* Step 2 Per-Service Line-Item Cards */
  .gr-bill-lines-list {
    display: flex;
    flex-direction: column;
    gap: 0.85rem;
    margin-bottom: 1.35rem;
  }
  .gr-bill-line-card {
    border: 1px solid var(--line, #e5e7eb);
    border-radius: 12px;
    background: var(--surface, #ffffff);
    padding: 0.95rem 1.1rem;
    transition: border-color 0.15s ease, background-color 0.15s ease;
  }
  .gr-bill-line-card.is-waived {
    border-color: rgba(5, 150, 105, 0.45);
    background: rgba(5, 150, 105, 0.04);
  }
  .gr-bill-line-card.has-error {
    border-color: var(--err, #dc2626);
  }
  .gr-bill-line-top {
    display: flex;
    justify-content: space-between;
    align-items: flex-start;
    gap: 1rem;
    flex-wrap: wrap;
    margin-bottom: 0.75rem;
  }
  .gr-bill-line-title {
    font-weight: 700;
    font-size: 0.96rem;
    color: var(--ink, #111827);
  }
  .gr-bill-line-pricing {
    text-align: right;
    min-width: 110px;
  }
  .gr-bill-line-net {
    font-weight: 800;
    font-size: 1.05rem;
    color: var(--ink, #111827);
  }
  .gr-bill-line-strike {
    text-decoration: line-through;
    color: var(--muted, #6b7280);
    font-size: 0.8rem;
    margin-right: 0.35rem;
  }
  .gr-bill-line-controls {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 0.75rem;
    flex-wrap: wrap;
    padding-top: 0.7rem;
    border-top: 1px dashed var(--line, #e5e7eb);
  }
  .gr-bill-discount-group {
    display: flex;
    align-items: center;
    gap: 0.5rem;
    flex-wrap: wrap;
    flex: 1 1 260px;
  }
  .gr-bill-discount-group select {
    width: auto;
    min-width: 145px;
    height: 36px;
    padding: 0 0.65rem;
    font-size: 0.84rem;
  }
  .gr-bill-value-wrap {
    display: inline-flex;
    align-items: center;
    position: relative;
  }
  .gr-bill-value-wrap input {
    width: 108px;
    height: 36px;
    padding: 0 1.8rem 0 0.6rem;
    font-size: 0.86rem;
    font-weight: 600;
  }
  .gr-bill-value-unit {
    position: absolute;
    right: 0.55rem;
    font-size: 0.8rem;
    font-weight: 700;
    color: var(--muted, #6b7280);
    pointer-events: none;
  }
  .gr-bill-waive-divider {
    font-size: 0.76rem;
    text-transform: uppercase;
    letter-spacing: 0.04em;
    color: var(--muted, #9ca3af);
    font-weight: 600;
  }
  .gr-bill-waive-btn {
    height: 36px;
    padding: 0 0.85rem;
    border-radius: 999px;
    font-size: 0.82rem;
    font-weight: 700;
    border: 1.5px solid var(--brand, #0e8a75);
    background: transparent;
    color: var(--brand, #0e8a75);
    cursor: pointer;
    white-space: nowrap;
    transition: background-color 0.15s ease, color 0.15s ease;
  }
  .gr-bill-waive-btn:hover {
    background: rgba(14, 138, 117, 0.08);
  }
  .gr-bill-waive-btn.is-active {
    background: #059669;
    border-color: #059669;
    color: #ffffff;
  }
  .gr-bill-reason-row {
    margin-top: 0.65rem;
    display: none;
  }
  .gr-bill-reason-row input {
    width: 100%;
    height: 36px;
    font-size: 0.84rem;
    padding: 0 0.7rem;
  }
  .gr-bill-line-error {
    color: var(--err, #dc2626);
    font-size: 0.8rem;
    font-weight: 600;
    margin-top: 0.45rem;
    display: none;
  }

  /* Step 2 Payment Settlement 2-Column Hierarchy */
  .gr-bill-settlement-grid {
    display: grid;
    grid-template-columns: minmax(0, 1.05fr) minmax(0, 0.95fr);
    gap: 1.15rem;
    padding: 1.2rem;
    border-radius: 12px;
    border: 1.5px solid rgba(14, 138, 117, 0.28);
    background: var(--surface-alt, #f9fafb);
  }
  .gr-bill-received-row {
    display: flex;
    gap: 0.5rem;
    align-items: center;
  }
  .gr-bill-received-row input {
    flex: 1 1 auto;
    font-size: 1.12rem;
    font-weight: 700;
    height: 42px;
  }
  .gr-bill-summary-card {
    background: var(--surface, #ffffff);
    border: 1px solid var(--line, #e5e7eb);
    border-radius: 10px;
    padding: 1rem 1.1rem;
    display: flex;
    flex-direction: column;
    gap: 0.5rem;
  }
  .gr-bill-summary-row {
    display: flex;
    justify-content: space-between;
    align-items: baseline;
    gap: 0.75rem;
    font-size: 0.9rem;
  }
  .gr-bill-summary-total {
    padding-top: 0.6rem;
    margin-top: 0.15rem;
    border-top: 1.5px solid var(--line, #e5e7eb);
    font-size: 1.1rem;
    font-weight: 800;
  }
  .gr-bill-change-box {
    margin-top: 0.35rem;
    padding: 0.65rem 0.8rem;
    border-radius: 8px;
    background: var(--surface-alt, #f9fafb);
    border: 1px solid var(--line, #e5e7eb);
    display: flex;
    justify-content: space-between;
    align-items: baseline;
  }

  @media (max-width: 720px) {
    dialog#add-billing-modal.gr-bill-dialog {
      width: 96vw;
      max-height: 94vh;
    }
    .gr-bill-modal-head,
    .gr-bill-modal-body,
    .gr-bill-modal-foot {
      padding-left: 1rem;
      padding-right: 1rem;
    }
    .gr-bill-settlement-grid {
      grid-template-columns: 1fr;
    }
    .gr-bill-line-controls {
      align-items: stretch;
    }
  }
</style>

<div class="page-head gr-billing-head">
  <div>
    <p class="eyebrow">Grooming Services Workspace</p>
    <h1>Billing &amp; Payments</h1>
    <p class="muted">Settle completed grooming sessions, apply per-service discounts or ₱0 waivers, and issue printable receipts.</p>
  </div>
  <div>
    <button type="button" class="btn primary" id="add-billing-btn" onclick="openAddBillingModal()">
      + Add Billing
    </button>
  </div>
</div>

<!-- SECTION 1: Completed Appointments Awaiting Payment -->
<section class="card gr-billing-section" aria-labelledby="awaiting-billing-title">
  <div class="gr-billing-section-head">
    <div>
      <h2 id="awaiting-billing-title" style="margin: 0; font-size: 1.2rem;">
        Completed Appointments Awaiting Payment (<?= count($ongoing) ?>)
      </h2>
      <p class="caption muted" style="margin: 0.2rem 0 0 0;">
        Completed grooming sessions ready for invoicing, per-service adjustments, and payment settlement.
      </p>
    </div>
    <span class="caption muted"><?= date('F j, Y') ?></span>
  </div>

  <?php if (empty($ongoing)): ?>
    <div class="empty" style="padding: 2rem 1rem; text-align: center;">
      <p class="muted" style="margin: 0;">No completed grooming appointments are currently awaiting payment.</p>
    </div>
  <?php else: ?>
    <div class="gr-billing-table-wrap">
      <table class="gr-billing-table">
        <thead>
          <tr>
            <th>Appt #</th>
            <th>Customer &amp; Pet</th>
            <th>Schedule</th>
            <th>Services</th>
            <th style="text-align: right;">Subtotal</th>
            <th style="text-align: right;">Actions</th>
          </tr>
        </thead>
        <tbody>
          <?php foreach ($ongoing as $item): ?>
            <tr>
              <td class="tabular" style="font-weight: 700;">#<?= (int)$item['appointment_id'] ?></td>
              <td>
                <div style="font-weight: 600;">
                  <?= e($item['customer_display_name']) ?>
                  <?php if (!empty($item['customer_id_display'])): ?>
                    <span class="caption muted">(#<?= (int)$item['customer_id_display'] ?>)</span>
                  <?php else: ?>
                    <span class="meta-label">Guest</span>
                  <?php endif; ?>
                </div>
                <div class="caption muted" style="margin-top: 0.15rem;"><?= e($item['pets_summary']) ?></div>
              </td>
              <td>
                <div style="font-weight: 500;"><?= e($item['formatted_date'] ?? '') ?></div>
                <div class="caption muted"><?= e($item['time_coverage']) ?></div>
              </td>
              <td style="font-size: 0.88rem; color: var(--muted, #4b5563);"><?= e($item['services_summary']) ?></td>
              <td class="tabular" style="text-align: right; font-weight: 700; color: var(--brand, #0e8a75);">
                ₱<?= number_format((float)($item['total_amount'] ?? 0), 2) ?>
              </td>
              <td style="text-align: right;">
                <div class="gr-billing-actions">
                  <button type="button" class="btn primary btn-sm" onclick="startBillingForAppointment(<?= (int)$item['appointment_id'] ?>)">
                    Process Bill
                  </button>
                </div>
              </td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  <?php endif; ?>
</section>

<!-- SECTION 2: Recently Completed & Settled Appointments -->
<section class="card gr-billing-section" style="margin-bottom: 2rem;" aria-labelledby="settled-billing-title">
  <div class="gr-billing-section-head">
    <div>
      <h2 id="settled-billing-title" style="margin: 0; font-size: 1.2rem;">
        Recently Completed &amp; Settled Appointments (<?= count($completed) ?>)
      </h2>
      <p class="caption muted" style="margin: 0.2rem 0 0 0;">
        Recent grooming sessions with settled payments and printable service receipts.
      </p>
    </div>
  </div>

  <?php if (empty($completed)): ?>
    <div class="empty" style="padding: 2rem 1rem; text-align: center;">
      <p class="muted" style="margin: 0;">No grooming appointments have been billed and paid yet.</p>
    </div>
  <?php else: ?>
    <div class="gr-billing-table-wrap">
      <table class="gr-billing-table">
        <thead>
          <tr>
            <th>Invoice #</th>
            <th>Appt #</th>
            <th>Customer &amp; Pet</th>
            <th>Method</th>
            <th style="text-align: right;">Amount Settled</th>
            <th style="text-align: center;">Status</th>
            <th style="text-align: right;">Receipt</th>
          </tr>
        </thead>
        <tbody>
          <?php foreach ($completed as $c): ?>
            <?php
              $bMeta = is_array($c['billing_meta'] ?? null) ? $c['billing_meta'] : [];
              $cDiscount = (float)($bMeta['discount_total'] ?? 0);
              $cMethod = strtolower((string)($c['payment_method'] ?? ''));
              $cMethodLabel = match ($cMethod) {
                  'gcash' => 'GCash',
                  'maya' => 'Maya',
                  'other' => 'Other / Card',
                  'waived', 'complimentary' => 'Waived',
                  default => ((float)($c['total_amount'] ?? 0) <= 0.0 ? 'Waived' : 'Cash'),
              };
            ?>
            <tr>
              <td class="tabular" style="font-weight: 700;">#INV-<?= (int)($c['invoice_id'] ?? 0) ?></td>
              <td class="tabular" style="font-weight: 600; color: var(--brand, #0e8a75);">#<?= (int)$c['appointment_id'] ?></td>
              <td>
                <div style="font-weight: 600;"><?= e($c['customer_display_name']) ?></div>
                <div class="caption muted"><?= e($c['pets_summary']) ?></div>
              </td>
              <td><span class="meta-label"><?= e($cMethodLabel) ?></span></td>
              <td class="tabular" style="text-align: right; font-weight: 700; color: #059669; font-size: 0.98rem;">
                ₱<?= number_format((float)($c['total_amount'] ?? 0), 2) ?>
                <?php if ($cDiscount > 0.0): ?>
                  <div class="caption" style="color: #059669; font-weight: 600;">Discount: -₱<?= number_format($cDiscount, 2) ?></div>
                <?php endif; ?>
              </td>
              <td style="text-align: center;"><span class="status ok">Paid</span></td>
              <td style="text-align: right;">
                <button type="button" class="btn ghost btn-sm" onclick="openGroomingReceiptModal(<?= (int)$c['appointment_id'] ?>)">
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
<!-- MODAL: PROCESS BILL / + ADD BILLING                                       -->
<!-- ========================================================================= -->
<dialog class="modal gr-bill-dialog" id="add-billing-modal" aria-labelledby="add-billing-modal-title">
  <div class="gr-bill-shell">
    <div class="gr-bill-modal-head">
      <div>
        <h2 id="add-billing-modal-title" style="margin: 0; font-size: 1.25rem;">Process Bill</h2>
        <p class="caption muted" id="add-billing-modal-subtitle" style="margin: 0.2rem 0 0 0;">
          Select a completed grooming session to review services, apply discounts or waivers, and settle payment.
        </p>
      </div>
      <button type="button" class="btn ghost btn-sm" data-modal-close onclick="closeAddBillingModal()" aria-label="Close modal" style="font-size: 1.15rem; line-height: 1; padding: 0.35rem 0.6rem;">&times;</button>
    </div>

    <div class="gr-bill-modal-body">
      <!-- Step 1: Appointment Selection (Walk-in vs Reserved) -->
      <div id="billing-step-1">
        <div class="gr-bill-type-toggle" role="radiogroup" aria-label="Transaction Type">
          <label class="gr-bill-type-pill">
            <input type="radio" name="billing_type" value="walkin" checked onchange="toggleBillingType('walkin')">
            <span>Walk-in Customer</span>
          </label>
          <label class="gr-bill-type-pill">
            <input type="radio" name="billing_type" value="reserved" onchange="toggleBillingType('reserved')">
            <span>Reserved Booking</span>
          </label>
        </div>

        <div id="billing-search-wrap" style="margin-bottom: 1rem;">
          <div class="field" style="margin: 0;">
            <label id="billing-search-label" for="billing-search-input" class="caption" style="display: block; font-weight: 600; margin-bottom: 0.3rem;">
              Search Walk-in by Guest Customer Name
            </label>
            <div style="display: flex; gap: 0.5rem; align-items: center;">
              <div style="position: relative; flex: 1;">
                <input type="search" id="billing-search-input" placeholder="Enter guest customer name..." style="width: 100%; padding-right: 2.2rem;" oninput="handleBillingSearchInput(this.value)">
                <span id="billing-search-spinner" style="position: absolute; right: 0.65rem; top: 50%; transform: translateY(-50%); font-size: 0.82rem; color: var(--muted, #6b7280); display: none;">…</span>
              </div>
              <button type="button" class="btn ghost btn-sm" onclick="runBillingSearchImmediate()" title="Refresh eligible appointments">Refresh</button>
            </div>
            <p class="caption muted" style="margin: 0.3rem 0 0 0;" id="billing-search-hint">
              Only Completed grooming appointments awaiting payment appear here.
            </p>
          </div>
        </div>

        <div id="billing-results-container" class="gr-bill-search-results">
          <!-- Injected dynamically via JS -->
        </div>
      </div>

      <!-- Step 2: Per-Service Adjustments & Payment Settlement Form -->
      <div id="billing-step-2" style="display: none;">
        <div class="gr-bill-appt-banner">
          <div>
            <div style="font-weight: 700; font-size: 1.05rem;" id="b-appt-title">Appointment #---</div>
            <div class="caption muted" id="b-customer-info" style="margin-top: 0.2rem;">Customer: ---</div>
            <div class="caption muted" id="b-pets-info" style="margin-top: 0.1rem;">Pets: ---</div>
          </div>
          <div style="display: flex; gap: 0.45rem; flex-wrap: wrap;">
            <button type="button" class="btn ghost btn-sm" onclick="backToBillingSelection()">&larr; Change Appointment</button>
          </div>
        </div>

        <form method="post" action="/grooming/receptionist/billing/settle" id="settle-payment-form">
          <?= \App\Core\CSRF::field() ?>
          <input type="hidden" name="appointment_id" id="b-hidden-appt-id">

          <!-- Services & Per-Service Adjustments -->
          <div style="margin-bottom: 0.65rem; display: flex; justify-content: space-between; align-items: baseline; flex-wrap: wrap; gap: 0.5rem;">
            <h3 style="margin: 0; font-size: 0.98rem;">Services &amp; Adjustments</h3>
            <span class="caption muted">Choose a ₱ or % discount per service, or click <strong>Charge ₱0</strong> to waive it.</span>
          </div>

          <div id="billing-breakdown-tbody" class="gr-bill-lines-list">
            <!-- Per-service line cards injected via JS -->
          </div>
          <div id="b-adjustment-error" class="caption" role="alert" style="color: var(--err, #dc2626); margin: -0.6rem 0 1rem 0; font-weight: 600; display: none;"></div>

          <!-- Payment Settlement Panel -->
          <div class="gr-bill-settlement-grid">
            <div>
              <h4 style="margin: 0 0 0.85rem 0; font-size: 0.95rem; color: var(--ink, #111827);">Payment Details</h4>

              <div class="field" style="margin-bottom: 0.85rem;">
                <label for="b-payment-method" class="caption" style="display: block; font-weight: 600; margin-bottom: 0.3rem;">
                  Payment Method *
                </label>
                <select id="b-payment-method" name="payment_method" required style="width: 100%; font-weight: 600; height: 42px;">
                  <option value="cash">Cash</option>
                  <option value="gcash">GCash</option>
                  <option value="maya">Maya</option>
                  <option value="other">Other / Card</option>
                  <option value="waived" hidden>Waived / Complimentary (₱0.00)</option>
                </select>
              </div>

              <div class="field" style="margin-bottom: 0;">
                <label for="b-payment-received" class="caption" style="display: block; font-weight: 600; margin-bottom: 0.3rem;">
                  Payment Received (₱) *
                </label>
                <div class="gr-bill-received-row">
                  <input type="number" id="b-payment-received" name="payment_received" step="0.01" min="0" required placeholder="0.00" oninput="calculateChange()">
                  <button type="button" class="btn ghost btn-sm" id="b-exact-amount-btn" onclick="fillExactPayment()" style="height: 42px; white-space: nowrap;">Exact</button>
                </div>
                <div id="b-payment-warning" class="caption" role="alert" style="color: var(--err, #dc2626); margin-top: 0.4rem; font-weight: 600; min-height: 1.2rem; visibility: hidden;">
                  Payment received must cover the final total due.
                </div>
              </div>
            </div>

            <div class="gr-bill-summary-card">
              <div class="caption muted" style="text-transform: uppercase; font-weight: 700; letter-spacing: 0.04em; margin-bottom: 0.15rem;">
                Billing Summary
              </div>
              <div class="gr-bill-summary-row">
                <span class="muted">Original Subtotal</span>
                <span class="tabular" id="b-original-subtotal-display">₱0.00</span>
              </div>
              <div id="b-discount-summary-row" class="gr-bill-summary-row" style="display: none; color: #059669; font-weight: 600;">
                <span>Discounts / Waivers</span>
                <span class="tabular" id="b-total-discount-display">-₱0.00</span>
              </div>
              <div class="gr-bill-summary-row gr-bill-summary-total">
                <span>Final Total Due</span>
                <span class="tabular" style="color: var(--brand, #0e8a75); font-size: 1.3rem;" id="b-total-cost-display">₱0.00</span>
              </div>
              <div class="gr-bill-change-box">
                <span class="caption muted" style="font-weight: 700; text-transform: uppercase;">Change Due</span>
                <span class="tabular" style="font-size: 1.12rem; font-weight: 800;" id="b-change-display">₱0.00</span>
              </div>
            </div>
          </div>
        </form>
      </div>
    </div>

    <!-- Sticky Footer Actions -->
    <div class="gr-bill-modal-foot" id="billing-modal-footer">
      <button type="button" class="btn ghost btn-sm" onclick="closeAddBillingModal()">Cancel</button>
      <button type="submit" form="settle-payment-form" class="btn primary" id="b-submit-settle-btn" style="display: none;">
        Settle &amp; Generate Receipt
      </button>
    </div>
  </div>
</dialog>

<script>
var currentBillingType = 'walkin';
var currentOriginalTotal = 0.0;
var currentTotalAmount = 0.0;
var currentBillingItems = [];
var billingHasAdjustmentError = false;
var billingSearchTimer = null;
var billingSearchAbortController = null;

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

function toggleBillingType(type) {
  currentBillingType = type;
  var label = document.getElementById('billing-search-label');
  var input = document.getElementById('billing-search-input');
  if (type === 'walkin') {
    label.textContent = 'Search Walk-in by Guest Customer Name';
    input.placeholder = 'Enter guest customer name...';
  } else {
    label.textContent = 'Search Reserved Booking by Appointment ID or Customer Name #CustomerID';
    input.placeholder = 'e.g. #101 or Evelyn Sterling #1...';
  }
  runBillingSearchImmediate();
}

function handleBillingSearchInput(val) {
  clearTimeout(billingSearchTimer);
  var spinner = document.getElementById('billing-search-spinner');
  if (spinner) spinner.style.display = 'inline-block';
  billingSearchTimer = setTimeout(function() {
    runBillingSearch(val);
  }, 220);
}

function refreshBillingSearch() {
  runBillingSearchImmediate();
}

function runBillingSearchImmediate() {
  clearTimeout(billingSearchTimer);
  var input = document.getElementById('billing-search-input');
  var q = input ? input.value.trim() : '';
  runBillingSearch(q);
}

function onBillingSearch(query) {
  runBillingSearch(query);
}

function runBillingSearch(query) {
  var spinner = document.getElementById('billing-search-spinner');
  if (spinner) spinner.style.display = 'inline-block';

  if (billingSearchAbortController) {
    billingSearchAbortController.abort();
  }
  if (window.AbortController) {
    billingSearchAbortController = new AbortController();
  }

  var container = document.getElementById('billing-results-container');
  if (container) container.style.opacity = '0.6';

  var fetchOpts = billingSearchAbortController ? { signal: billingSearchAbortController.signal } : {};

  fetch('/grooming/receptionist/billing/search-appointments?type=' + currentBillingType + '&q=' + encodeURIComponent(query || ''), fetchOpts)
    .then(function(res) { return res.json(); })
    .then(function(data) {
      if (container) container.style.opacity = '1';
      if (spinner) spinner.style.display = 'none';

      if (!data.ok || !data.appointments || data.appointments.length === 0) {
        if (container) {
          container.innerHTML = '<div style="padding: 1.5rem; text-align: center; color: var(--muted, #6b7280); font-size: 0.9rem;">' +
                                  'No eligible completed appointments awaiting payment were found.' +
                                '</div>';
        }
        return;
      }
      var html = '';
      data.appointments.forEach(function(a) {
        html += '<div class="gr-bill-result-card">' +
                  '<div>' +
                    '<div style="font-weight: 700; font-size: 0.95rem;">' +
                      '#' + a.appointment_id + ' — ' + escapeHtml(a.customer_display_name) +
                      (a.customer_id_display ? ' <span class="caption muted">(#' + a.customer_id_display + ')</span>' : ' <span class="meta-label">Guest</span>') +
                    '</div>' +
                    '<div class="caption muted" style="margin-top: 0.2rem;">' + escapeHtml(a.pets_summary) + ' · ' + escapeHtml(a.services_summary) + '</div>' +
                  '</div>' +
                  '<div style="display: flex; align-items: center; gap: 0.85rem;">' +
                    '<div class="tabular" style="font-weight: 800; color: var(--brand, #0e8a75); font-size: 1.02rem;">₱' + parseFloat(a.total_amount || 0).toFixed(2) + '</div>' +
                    '<button type="button" class="btn primary btn-sm" onclick="loadAppointmentForBilling(' + a.appointment_id + ')">Select &rarr;</button>' +
                  '</div>' +
                '</div>';
      });
      if (container) container.innerHTML = html;
    })
    .catch(function(err) {
      if (err.name === 'AbortError') return;
      if (container) {
        container.style.opacity = '1';
        container.innerHTML = '<div style="padding: 1rem; text-align: center; color: var(--err, #dc2626); font-size: 0.88rem;">Error searching appointments. Please try again.</div>';
      }
      if (spinner) spinner.style.display = 'none';
    });
}

function startBillingForAppointment(apptId) {
  openAddBillingModal();
  loadAppointmentForBilling(apptId);
}

function loadAppointmentForBilling(apptId) {
  fetch('/grooming/receptionist/billing/appointments/' + apptId)
    .then(function(res) { return res.json(); })
    .then(function(data) {
      if (!data.ok || !data.appointment) {
        alert(data.error || 'Failed to load appointment billing details.');
        return;
      }
      var a = data.appointment;
      document.getElementById('b-hidden-appt-id').value = a.appointment_id;
      document.getElementById('b-appt-title').textContent = 'Appointment #' + a.appointment_id + ' — ' + a.formatted_date;
      document.getElementById('b-customer-info').textContent = 'Customer: ' + a.customer_display_name + (a.customer_phone ? ' (' + a.customer_phone + ')' : '');
      document.getElementById('b-pets-info').textContent = 'Pets: ' + a.pets_summary;
      var previewLink = document.getElementById('b-preview-invoice-link');
      if (previewLink) {
        previewLink.href = '/grooming/receptionist/billing/appointments/' + a.appointment_id + '/receipt';
      }

      currentBillingItems = (a.billing_breakdown && a.billing_breakdown.items) ? a.billing_breakdown.items : [];
      currentOriginalTotal = parseFloat(a.total_amount || 0);
      currentTotalAmount = currentOriginalTotal;
      billingHasAdjustmentError = false;

      var settleForm = document.getElementById('settle-payment-form');
      if (settleForm) settleForm._submitting = false;

      var methodSel = document.getElementById('b-payment-method');
      if (methodSel) methodSel.value = 'cash';
      var recInput = document.getElementById('b-payment-received');
      if (recInput) recInput.value = '';

      var container = document.getElementById('billing-breakdown-tbody');
      var bHtml = '';
      currentBillingItems.forEach(function(it) {
        var sid = parseInt(it.service_id, 10);
        var origSub = parseFloat(it.subtotal || 0);
        var unitP = parseFloat(it.unit_price || 0);
        var qty = parseInt(it.quantity || 1, 10);
        bHtml += '<div class="gr-bill-line-card" data-billing-service-row="' + sid + '" data-original-subtotal="' + origSub.toFixed(2) + '">' +
                   '<div class="gr-bill-line-top">' +
                     '<div>' +
                       '<div class="gr-bill-line-title">' +
                         escapeHtml(it.service_name) +
                         (it.is_package ? ' <span class="meta-label">Package</span>' : '') +
                       '</div>' +
                       '<div class="caption muted tabular" style="margin-top: 0.15rem;">' +
                         qty + ' &times; ₱' + unitP.toFixed(2) + ' · Base ₱' + origSub.toFixed(2) +
                       '</div>' +
                     '</div>' +
                     '<div class="gr-bill-line-pricing tabular" data-net-subtotal="' + sid + '">' +
                       '<div class="gr-bill-line-net">₱' + origSub.toFixed(2) + '</div>' +
                     '</div>' +
                   '</div>' +
                   '<div class="gr-bill-line-controls">' +
                     '<div class="gr-bill-discount-group">' +
                       '<select name="adjustments[' + sid + '][mode]" data-adj-mode="' + sid + '" aria-label="Discount type for ' + escapeHtml(it.service_name) + '" onchange="onServiceAdjustmentChange(' + sid + ')">' +
                         '<option value="none">No Discount</option>' +
                         '<option value="fixed">Fixed ₱ Off</option>' +
                         '<option value="percent">Percentage % Off</option>' +
                         '<option value="waive">Waived (₱0.00)</option>' +
                       '</select>' +
                       '<div class="gr-bill-value-wrap" data-value-wrap="' + sid + '" style="display: none;">' +
                         '<input type="number" name="adjustments[' + sid + '][value]" data-adj-value="' + sid + '" step="0.01" min="0" placeholder="0.00" disabled oninput="recalculateBillingTotals()" aria-label="Discount value for ' + escapeHtml(it.service_name) + '">' +
                         '<span class="gr-bill-value-unit" data-value-unit="' + sid + '">₱</span>' +
                       '</div>' +
                     '</div>' +
                     '<span class="gr-bill-waive-divider" aria-hidden="true">or</span>' +
                     '<input type="hidden" name="adjustments[' + sid + '][charge_zero]" data-adj-zero="' + sid + '" value="0">' +
                     '<button type="button" class="gr-bill-waive-btn" data-waive-btn="' + sid + '" onclick="toggleWaiveService(' + sid + ')">Charge ₱0 (Waive)</button>' +
                   '</div>' +
                   '<div class="gr-bill-line-error" data-line-error="' + sid + '" role="alert"></div>' +
                   '<div class="gr-bill-reason-row" data-reason-wrap="' + sid + '">' +
                     '<input type="text" name="adjustments[' + sid + '][reason]" maxlength="120" placeholder="Adjustment reason (optional, e.g. Promo, Loyalty, Complimentary)">' +
                   '</div>' +
                 '</div>';
      });
      container.innerHTML = bHtml;

      recalculateBillingTotals();

      document.getElementById('billing-step-1').style.display = 'none';
      document.getElementById('billing-step-2').style.display = 'block';
      var submitBtn = document.getElementById('b-submit-settle-btn');
      if (submitBtn) submitBtn.style.display = 'inline-flex';
      var subTitle = document.getElementById('add-billing-modal-subtitle');
      if (subTitle) subTitle.textContent = 'Review per-service charges, apply discounts or ₱0 waivers, and settle payment.';
    });
}

function backToBillingSelection() {
  document.getElementById('billing-step-1').style.display = 'block';
  document.getElementById('billing-step-2').style.display = 'none';
  var submitBtn = document.getElementById('b-submit-settle-btn');
  if (submitBtn) submitBtn.style.display = 'none';
  var subTitle = document.getElementById('add-billing-modal-subtitle');
  if (subTitle) subTitle.textContent = 'Select a completed grooming session to review services, apply discounts or waivers, and settle payment.';
}

function fillExactPayment() {
  var recInput = document.getElementById('b-payment-received');
  if (!recInput) return;
  recInput.value = Math.max(0, currentTotalAmount).toFixed(2);
  calculateChange();
  recInput.focus();
}

function onServiceAdjustmentChange(sid) {
  var modeEl = document.querySelector('[data-adj-mode="' + sid + '"]');
  var valEl = document.querySelector('[data-adj-value="' + sid + '"]');
  var valWrap = document.querySelector('[data-value-wrap="' + sid + '"]');
  var unitEl = document.querySelector('[data-value-unit="' + sid + '"]');
  var zeroEl = document.querySelector('[data-adj-zero="' + sid + '"]');
  var btnEl = document.querySelector('[data-waive-btn="' + sid + '"]');
  var reasonWrap = document.querySelector('[data-reason-wrap="' + sid + '"]');
  if (!modeEl || !valEl || !zeroEl) return;

  var mode = modeEl.value;
  if (mode === 'waive') {
    zeroEl.value = '1';
    valEl.value = '';
    valEl.setAttribute('disabled', 'disabled');
    if (valWrap) valWrap.style.display = 'none';
    if (btnEl) {
      btnEl.textContent = 'Waived (₱0.00) · Undo';
      btnEl.classList.add('is-active');
    }
    if (reasonWrap) reasonWrap.style.display = 'block';
  } else if (mode === 'fixed' || mode === 'percent') {
    zeroEl.value = '0';
    valEl.removeAttribute('disabled');
    valEl.placeholder = mode === 'percent' ? '0' : '0.00';
    if (valWrap) valWrap.style.display = 'inline-flex';
    if (unitEl) unitEl.textContent = mode === 'percent' ? '%' : '₱';
    if (btnEl) {
      btnEl.textContent = 'Charge ₱0 (Waive)';
      btnEl.classList.remove('is-active');
    }
    if (reasonWrap) reasonWrap.style.display = 'block';
  } else {
    zeroEl.value = '0';
    valEl.value = '';
    valEl.setAttribute('disabled', 'disabled');
    if (valWrap) valWrap.style.display = 'none';
    if (btnEl) {
      btnEl.textContent = 'Charge ₱0 (Waive)';
      btnEl.classList.remove('is-active');
    }
    if (reasonWrap) reasonWrap.style.display = 'none';
  }
  recalculateBillingTotals();
}

function toggleWaiveService(sid) {
  var modeEl = document.querySelector('[data-adj-mode="' + sid + '"]');
  if (!modeEl) return;
  modeEl.value = (modeEl.value === 'waive') ? 'none' : 'waive';
  onServiceAdjustmentChange(sid);
}

function recalculateBillingTotals() {
  var origSum = 0.0;
  var discSum = 0.0;
  var globalError = '';

  var rows = document.querySelectorAll('[data-billing-service-row]');
  rows.forEach(function(row) {
    var sid = row.getAttribute('data-billing-service-row');
    var origSub = parseFloat(row.getAttribute('data-original-subtotal') || '0') || 0;
    var modeEl = document.querySelector('[data-adj-mode="' + sid + '"]');
    var valEl = document.querySelector('[data-adj-value="' + sid + '"]');
    var netCell = document.querySelector('[data-net-subtotal="' + sid + '"]');
    var lineErrEl = document.querySelector('[data-line-error="' + sid + '"]');
    var mode = modeEl ? modeEl.value : 'none';
    var rawVal = valEl ? parseFloat(valEl.value) : 0;
    if (isNaN(rawVal)) rawVal = 0;

    var disc = 0.0;
    var waived = false;
    var lineErr = '';

    if (mode === 'waive') {
      disc = origSub;
      waived = true;
    } else if (mode === 'fixed') {
      if (rawVal < 0) {
        lineErr = 'Discount amount cannot be negative.';
      } else if (rawVal - origSub > 0.005) {
        lineErr = 'Discount cannot exceed this service\'s base price (₱' + origSub.toFixed(2) + ').';
        disc = origSub;
      } else {
        disc = Math.round(rawVal * 100) / 100;
        if (disc >= origSub && origSub > 0) waived = true;
      }
    } else if (mode === 'percent') {
      if (rawVal < 0 || rawVal > 100) {
        lineErr = 'Percentage discount must be between 0% and 100%.';
      } else {
        disc = Math.round((origSub * (rawVal / 100.0)) * 100) / 100;
        if (rawVal >= 100 || (disc >= origSub && origSub > 0)) {
          disc = origSub;
          waived = true;
        }
      }
    }

    if (lineErr) {
      globalError = lineErr;
      row.classList.add('has-error');
      if (lineErrEl) {
        lineErrEl.textContent = lineErr;
        lineErrEl.style.display = 'block';
      }
    } else {
      row.classList.remove('has-error');
      if (lineErrEl) {
        lineErrEl.textContent = '';
        lineErrEl.style.display = 'none';
      }
    }

    row.classList.toggle('is-waived', waived);

    var net = Math.max(0, Math.round((origSub - disc) * 100) / 100);
    origSum += origSub;
    discSum += disc;

    if (netCell) {
      if (waived) {
        netCell.innerHTML = '<div><span class="gr-bill-line-strike">₱' + origSub.toFixed(2) + '</span><span class="gr-bill-line-net" style="color: #059669;">₱0.00</span></div>' +
                            '<div style="margin-top: 0.2rem;"><span class="status ok" style="font-size: 0.7rem;">Waived</span></div>';
      } else if (disc > 0) {
        netCell.innerHTML = '<div><span class="gr-bill-line-strike">₱' + origSub.toFixed(2) + '</span><span class="gr-bill-line-net">₱' + net.toFixed(2) + '</span></div>' +
                            '<div class="caption" style="color: #059669; font-weight: 600;">-₱' + disc.toFixed(2) + '</div>';
      } else {
        netCell.innerHTML = '<div class="gr-bill-line-net">₱' + net.toFixed(2) + '</div>';
      }
    }
  });

  origSum = Math.round(origSum * 100) / 100;
  discSum = Math.round(discSum * 100) / 100;
  currentOriginalTotal = origSum;
  currentTotalAmount = Math.max(0, Math.round((origSum - discSum) * 100) / 100);
  billingHasAdjustmentError = globalError !== '';

  var errEl = document.getElementById('b-adjustment-error');
  if (errEl) {
    errEl.textContent = globalError;
    errEl.style.display = globalError ? 'block' : 'none';
  }

  var origDisp = document.getElementById('b-original-subtotal-display');
  if (origDisp) origDisp.textContent = '₱' + origSum.toFixed(2);

  var discRow = document.getElementById('b-discount-summary-row');
  var discDisp = document.getElementById('b-total-discount-display');
  if (discRow && discDisp) {
    discRow.style.display = discSum > 0 ? 'flex' : 'none';
    discDisp.textContent = '-₱' + discSum.toFixed(2);
  }

  var totalDisp = document.getElementById('b-total-cost-display');
  if (totalDisp) totalDisp.textContent = '₱' + currentTotalAmount.toFixed(2);

  var methodSel = document.getElementById('b-payment-method');
  var waivedOpt = methodSel ? methodSel.querySelector('option[value="waived"]') : null;
  var recInput = document.getElementById('b-payment-received');
  var exactBtn = document.getElementById('b-exact-amount-btn');

  if (currentTotalAmount <= 0) {
    if (waivedOpt) waivedOpt.hidden = false;
    if (methodSel) methodSel.value = 'waived';
    if (recInput && (recInput.value === '' || parseFloat(recInput.value) > 0)) {
      recInput.value = '0.00';
    }
    if (exactBtn) exactBtn.style.display = 'none';
  } else {
    if (waivedOpt) waivedOpt.hidden = true;
    if (methodSel && methodSel.value === 'waived') methodSel.value = 'cash';
    if (exactBtn) exactBtn.style.display = 'inline-flex';
  }

  calculateChange();
}

function calculateChange() {
  var recInput = document.getElementById('b-payment-received');
  var recVal = parseFloat(recInput ? recInput.value : 0);
  if (isNaN(recVal)) recVal = 0;
  var change = Math.round((recVal - currentTotalAmount) * 100) / 100;
  var warning = document.getElementById('b-payment-warning');
  var submitBtn = document.getElementById('b-submit-settle-btn');
  var changeDisplay = document.getElementById('b-change-display');

  if (billingHasAdjustmentError) {
    if (submitBtn) submitBtn.setAttribute('disabled', '');
    return;
  }

  if (currentTotalAmount <= 0) {
    if (changeDisplay) changeDisplay.textContent = '₱0.00';
    if (warning) warning.style.visibility = 'hidden';
    if (submitBtn) {
      submitBtn.removeAttribute('disabled');
      submitBtn.textContent = 'Settle & Issue Receipt (₱0.00)';
    }
    return;
  }

  if (submitBtn) {
    submitBtn.textContent = 'Settle & Generate Receipt';
  }

  if (change < 0) {
    if (changeDisplay) changeDisplay.textContent = '₱0.00';
    if (warning) warning.style.visibility = 'visible';
    if (submitBtn) submitBtn.setAttribute('disabled', '');
  } else {
    if (changeDisplay) changeDisplay.textContent = '₱' + change.toFixed(2);
    if (warning) warning.style.visibility = 'hidden';
    if (submitBtn) submitBtn.removeAttribute('disabled');
  }
}

function escapeHtml(str) {
  return String(str || '').replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
}

document.addEventListener('DOMContentLoaded', function() {
  var dlg = document.getElementById('add-billing-modal');
  if (dlg) {
    dlg.addEventListener('cancel', function() {
      document.body.classList.remove('has-modal-open');
    });
    var mouseDownOutside = false;
    dlg.addEventListener('mousedown', function(e) {
      mouseDownOutside = (e.target === dlg);
    });
    dlg.addEventListener('click', function(e) {
      if (e.target === dlg && mouseDownOutside) {
        closeAddBillingModal();
      }
      mouseDownOutside = false;
    });
  }

  var settleForm = document.getElementById('settle-payment-form');
  if (settleForm) {
    settleForm.addEventListener('submit', function(e) {
      if (billingHasAdjustmentError || settleForm._submitting) {
        e.preventDefault();
        return false;
      }
      var submitBtn = document.getElementById('b-submit-settle-btn');
      if (submitBtn) {
        submitBtn.setAttribute('disabled', 'disabled');
        submitBtn.textContent = 'Processing Payment...';
      }
      settleForm._submitting = true;
    });
  }

  // Support deep links /grooming/receptionist/billing?bill={id} and ?receipt={id}
  try {
    var params = new URLSearchParams(window.location.search);
    var billId = parseInt(params.get('bill') || '0', 10);
    var receiptId = parseInt(params.get('receipt') || '0', 10);
    if (billId > 0) {
      startBillingForAppointment(billId);
    } else if (receiptId > 0 && typeof openGroomingReceiptModal === 'function') {
      openGroomingReceiptModal(receiptId);
      if (window.history && typeof window.history.replaceState === 'function') {
        window.history.replaceState({}, '', '/grooming/receptionist/billing');
      }
    }
  } catch (e) {}
});
</script>
<?php require __DIR__ . '/_receipt_modal.php'; ?>
