<?php
$title = $title ?? 'Billing · Grooming Services Receptionist';
$ongoing = $ongoingAppointments ?? [];
$completed = $recentlyCompleted ?? [];
?>

<div class="page-head" style="margin-bottom: 1.5rem;">
  <div style="display: flex; justify-content: space-between; align-items: flex-start; flex-wrap: wrap; gap: 1rem; width: 100%;">
    <div>
      <p class="eyebrow">Grooming Services Workspace</p>
      <h1>Billing &amp; Payments</h1>
      <p class="muted">Settle payments for completed grooming sessions, generate verified service invoices, and review payment logs.</p>
    </div>
    <div>
      <!-- Mandatory + Add Billing Button -->
      <button type="button" class="btn primary" id="add-billing-btn" onclick="openAddBillingModal()">
        + Add Billing
      </button>
    </div>
  </div>
</div>

<!-- SECTION 1: Completed Appointments Awaiting Payment (Pending Payment) -->
<section class="card" style="margin-bottom: 1.5rem; padding: 1.5rem;">
  <div style="display: flex; justify-content: space-between; align-items: baseline; margin-bottom: 1rem;">
    <div>
      <h2 style="margin: 0; font-size: 1.25rem;">Completed Appointments Awaiting Payment (<?= count($ongoing) ?>)</h2>
      <p class="caption muted" style="margin: 0.2rem 0 0 0;">
        Completed grooming sessions ready for invoicing, per-service discounts or ₱0 waivers, and payment settlement.
      </p>
    </div>
    <span class="caption muted"><?= date('F j, Y') ?></span>
  </div>

  <?php if (empty($ongoing)): ?>
    <div class="empty" style="padding: 2rem 1rem; text-align: center;">
      <p class="muted" style="margin: 0;">No completed grooming appointments are currently awaiting payment.</p>
    </div>
  <?php else: ?>
    <div style="overflow-x: auto; width: 100%;">
      <table style="width: 100%; border-collapse: collapse;">
        <thead>
          <tr style="border-bottom: 1px solid var(--color-border, #e5e7eb); text-align: left; background: var(--color-bg-subtle, #f9fafb);">
            <th style="padding: 0.65rem 1rem; font-size: 0.75rem; font-weight: 600; text-transform: uppercase;">Appt #</th>
            <th style="padding: 0.65rem 1rem; font-size: 0.75rem; font-weight: 600; text-transform: uppercase;">Customer &amp; Pet</th>
            <th style="padding: 0.65rem 1rem; font-size: 0.75rem; font-weight: 600; text-transform: uppercase;">Schedule</th>
            <th style="padding: 0.65rem 1rem; font-size: 0.75rem; font-weight: 600; text-transform: uppercase;">Services</th>
            <th style="padding: 0.65rem 1rem; font-size: 0.75rem; font-weight: 600; text-transform: uppercase; text-align: right;">Subtotal</th>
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
                  <?= e($item['pets_summary']) ?>
                </div>
              </td>
              <td style="padding: 0.75rem 1rem;">
                <div style="font-weight: 500; color: var(--color-text, #374151);">
                  <?= e($item['formatted_date'] ?? '') ?>
                </div>
                <div class="caption muted"><?= e($item['time_coverage']) ?></div>
              </td>
              <td style="padding: 0.75rem 1rem; font-size: 0.85rem; color: var(--color-text, #4b5563);">
                <?= e($item['services_summary']) ?>
              </td>
              <td class="tabular" style="padding: 0.75rem 1rem; text-align: right; font-weight: 700; color: var(--brand, #0e8a75);">
                ₱<?= number_format((float)($item['total_amount'] ?? 0), 2) ?>
              </td>
              <td style="padding: 0.75rem 1rem; text-align: right;">
                <div style="display: flex; justify-content: flex-end; gap: 0.4rem; flex-wrap: wrap;">
                  <a href="/grooming/receptionist/billing/appointments/<?= (int)$item['appointment_id'] ?>/receipt" class="btn ghost btn-sm">
                    Invoice
                  </a>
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

<!-- SECTION 2: Recently Completed Appointments Card -->
<section class="card" style="margin-bottom: 2rem; padding: 1.5rem;">
  <div style="display: flex; justify-content: space-between; align-items: baseline; margin-bottom: 1rem;">
    <div>
      <h2 style="margin: 0; font-size: 1.25rem;">Recently Completed &amp; Settled Appointments (<?= count($completed) ?>)</h2>
      <p class="caption muted" style="margin: 0.2rem 0 0 0;">
        Recent Grooming sessions with settled payments and printable service receipts.
      </p>
    </div>
  </div>

  <?php if (empty($completed)): ?>
    <div class="empty" style="padding: 2rem 1rem; text-align: center;">
      <p class="muted" style="margin: 0;">No grooming appointments have been billed and paid yet.</p>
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
            <th style="padding: 0.65rem 1rem; font-size: 0.75rem; font-weight: 600; text-transform: uppercase; text-align: center;">Invoice Status</th>
            <th style="padding: 0.65rem 1rem; font-size: 0.75rem; font-weight: 600; text-transform: uppercase; text-align: right;">Receipt</th>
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
                <div class="caption muted"><?= e($c['pets_summary']) ?></div>
              </td>
              <td style="padding: 0.75rem 1rem;">
                <span class="meta-label">
                  <?= e($cMethodLabel) ?>
                </span>
              </td>
              <td class="tabular" style="padding: 0.75rem 1rem; text-align: right; font-weight: 700; color: #059669; font-size: 1rem;">
                ₱<?= number_format((float)($c['total_amount'] ?? 0), 2) ?>
                <?php if ($cDiscount > 0.0): ?>
                  <div class="caption" style="color: #059669; font-weight: 600;">Discount: -₱<?= number_format($cDiscount, 2) ?></div>
                <?php endif; ?>
              </td>
              <td style="padding: 0.75rem 1rem; text-align: center;">
                <span class="status ok">
                  Paid
                </span>
              </td>
              <td style="padding: 0.75rem 1rem; text-align: right;">
                <a href="/grooming/receptionist/billing/appointments/<?= (int)$c['appointment_id'] ?>/receipt" class="btn ghost btn-sm">
                  View Receipt
                </a>
              </td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  <?php endif; ?>
</section>

<!-- ========================================================================= -->
<!-- MODAL: + ADD BILLING (Step 1: Type Selection -> Step 2: Settle Payment)   -->
<!-- ========================================================================= -->
<dialog class="modal modal-wide" id="add-billing-modal" aria-labelledby="add-billing-modal-title">
  <div class="card" style="width: 100%; max-width: 780px; max-height: 92vh; overflow-y: auto; padding: 1.75rem; border: none; box-shadow: none;">
    
    <div class="modal-head" style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 1.25rem; border-bottom: 1px solid var(--color-border, #e5e7eb); padding: 0 0 0.75rem 0;">
      <div>
        <h2 id="add-billing-modal-title" style="margin: 0; font-size: 1.25rem;">+ Add Billing</h2>
        <p class="caption muted" style="margin: 0.2rem 0 0 0;">Select eligible completed session and process payment invoice.</p>
      </div>
      <button type="button" class="btn ghost btn-sm" data-modal-close onclick="closeAddBillingModal()" style="font-size: 1.25rem; line-height: 1; padding: 0.25rem 0.5rem;" aria-label="Close modal">✕</button>
    </div>

    <!-- Step 1: Appointment Selection (Walk-in vs Reserved) -->
    <div id="billing-step-1">
      <div style="margin-bottom: 1.25rem;">
        <span class="caption" style="font-weight: 600; display: block; margin-bottom: 0.4rem;">Select Transaction Type</span>
        <div style="display: flex; gap: 1.5rem;">
          <label style="display: flex; align-items: center; gap: 0.4rem; cursor: pointer; font-size: 0.95rem;">
            <input type="radio" name="billing_type" value="walkin" checked onchange="toggleBillingType('walkin')">
            <span><strong>Walk-in Customer</strong></span>
          </label>
          <label style="display: flex; align-items: center; gap: 0.4rem; cursor: pointer; font-size: 0.95rem;">
            <input type="radio" name="billing_type" value="reserved" onchange="toggleBillingType('reserved')">
            <span><strong>Reserved Booking</strong></span>
          </label>
        </div>
      </div>

      <!-- Search Section -->
      <div id="billing-search-wrap" style="margin-bottom: 1rem;">
        <div class="field" style="margin: 0; position: relative;">
          <label id="billing-search-label" for="billing-search-input" class="caption" style="display: block; font-weight: 600; margin-bottom: 0.25rem;">
            Search Walk-in by Guest Customer Name
          </label>
          <div style="display: flex; gap: 0.5rem; align-items: center;">
            <div style="position: relative; flex: 1;">
              <input type="search" id="billing-search-input" placeholder="Enter guest customer name..." style="width: 100%; padding-right: 2.2rem;" oninput="handleBillingSearchInput(this.value)">
              <span id="billing-search-spinner" style="position: absolute; right: 0.65rem; top: 50%; transform: translateY(-50%); font-size: 0.85rem; color: #6b7280; display: none;">⏳</span>
            </div>
            <button type="button" class="btn ghost btn-sm" onclick="runBillingSearchImmediate()" title="Refresh / Load eligible appointments">🔄 Refresh</button>
          </div>
          <p class="caption muted" style="margin: 0.25rem 0 0 0;" id="billing-search-hint">
            Only appointments with completed services awaiting payment (PENDING_PAYMENT) appear.
          </p>
        </div>
      </div>

      <!-- Search Results / Eligible Appointments List (min-height prevents container height jumping) -->
      <div id="billing-results-container" style="min-height: 180px; max-height: 280px; overflow-y: auto; display: flex; flex-direction: column; gap: 0.5rem; margin-bottom: 1rem; border: 1px dashed #e5e7eb; border-radius: 6px; padding: 0.5rem;">
        <!-- Injected dynamically via JS -->
      </div>
    </div>

    <!-- Step 2: Billing Breakdown, Per-Service Discounts / Waivers & Payment Settlement Form -->
    <div id="billing-step-2" style="display: none;">
      <div style="background: var(--color-bg-subtle, #f9fafb); padding: 1rem; border-radius: 8px; border: 1px solid var(--color-border, #e5e7eb); margin-bottom: 1.25rem;">
        <div style="display: flex; justify-content: space-between; align-items: baseline; flex-wrap: wrap; gap: 0.5rem;">
          <div>
            <div style="font-weight: 700; font-size: 1.1rem; color: var(--color-text, #111827);" id="b-appt-title">
              Appointment #---
            </div>
            <div class="caption muted" id="b-customer-info">Customer: ---</div>
            <div class="caption muted" id="b-pets-info">Pets: ---</div>
          </div>
          <div style="display: flex; gap: 0.45rem; flex-wrap: wrap;">
            <a href="#" id="b-preview-invoice-link" class="btn ghost btn-sm" target="_blank" rel="noopener">Preview Invoice</a>
            <button type="button" class="btn ghost btn-sm" onclick="backToBillingSelection()">&larr; Change Appointment</button>
          </div>
        </div>
      </div>

      <!-- Form wraps both per-service discounts/waivers and payment settlement -->
      <form method="post" action="/grooming/receptionist/billing/settle" id="settle-payment-form">
        <?= \App\Core\CSRF::field() ?>
        <input type="hidden" name="appointment_id" id="b-hidden-appt-id">

        <!-- Itemized Billing Breakdown Table with Per-Service Discounts / Charge ₱0 -->
        <div style="margin-bottom: 1.25rem;">
          <div style="display: flex; justify-content: space-between; align-items: baseline; margin-bottom: 0.5rem; flex-wrap: wrap; gap: 0.5rem;">
            <h3 style="margin: 0; font-size: 1rem;">Billing Breakdown &amp; Per-Service Adjustments</h3>
            <span class="caption muted">Apply a ₱ or % discount, or click <strong>Charge ₱0</strong> to waive a service.</span>
          </div>
          <div style="border: 1px solid var(--color-border, #e5e7eb); border-radius: 8px; overflow-x: auto;">
            <table style="width: 100%; border-collapse: collapse; font-size: 0.85rem;">
              <thead>
                <tr style="background: var(--color-bg-subtle, #f9fafb); border-bottom: 1px solid var(--color-border, #e5e7eb); text-align: left;">
                  <th style="padding: 0.55rem 0.7rem;">Service</th>
                  <th style="padding: 0.55rem 0.5rem; text-align: center;">Qty</th>
                  <th style="padding: 0.55rem 0.6rem; text-align: right;">Base</th>
                  <th style="padding: 0.55rem 0.7rem; min-width: 245px;">Discount / Charge ₱0</th>
                  <th style="padding: 0.55rem 0.7rem; text-align: right;">Net</th>
                </tr>
              </thead>
              <tbody id="billing-breakdown-tbody">
                <!-- Line items injected via JS -->
              </tbody>
            </table>
          </div>
          <div id="b-adjustment-error" class="caption" style="color: #dc2626; margin-top: 0.45rem; font-weight: 600; display: none;"></div>
        </div>

        <div style="background: #fdfefe; border: 1.5px solid #d1fae5; border-radius: 8px; padding: 1.25rem; margin-bottom: 1.25rem;">
          <h4 style="margin: 0 0 0.75rem 0; font-size: 0.95rem; color: #065f46;">Payment Settlement</h4>

          <!-- Payment Method: Placed BEFORE Total Cost -->
          <div class="field" style="margin-bottom: 0.75rem;">
            <label for="b-payment-method" class="caption" style="display: block; font-weight: 600; margin-bottom: 0.25rem;">
              Payment Method *
            </label>
            <select id="b-payment-method" name="payment_method" required style="width: 100%; font-weight: 600;">
              <option value="cash">Cash</option>
              <option value="gcash">GCash</option>
              <option value="maya">Maya</option>
              <option value="other">Other / Card</option>
              <option value="waived" hidden>Waived / Complimentary (₱0.00)</option>
            </select>
          </div>

          <!-- Subtotal, Discounts & Final Total Cost Display -->
          <div style="margin-bottom: 0.75rem; padding: 0.65rem 0; border-top: 1px dashed #d1d5db; border-bottom: 1px dashed #d1d5db; display: flex; flex-direction: column; gap: 0.35rem;">
            <div style="display: flex; justify-content: space-between; align-items: baseline; font-size: 0.88rem;">
              <span class="muted">Original Subtotal</span>
              <span class="tabular" id="b-original-subtotal-display">₱0.00</span>
            </div>
            <div id="b-discount-summary-row" style="display: none; justify-content: space-between; align-items: baseline; font-size: 0.88rem; color: #059669; font-weight: 600;">
              <span>Total Discounts / Waivers</span>
              <span class="tabular" id="b-total-discount-display">-₱0.00</span>
            </div>
            <div style="display: flex; justify-content: space-between; align-items: baseline; margin-top: 0.15rem;">
              <span style="font-weight: 700; font-size: 1.05rem; color: var(--color-text, #111827);">Final Total Cost</span>
              <span class="tabular" style="font-weight: 800; font-size: 1.35rem; color: var(--brand, #0e8a75);" id="b-total-cost-display">₱0.00</span>
            </div>
          </div>

          <!-- Payment Received Input -->
          <div class="field" style="margin-bottom: 0.75rem;">
            <label for="b-payment-received" class="caption" style="display: block; font-weight: 600; margin-bottom: 0.25rem;">
              Payment Received (₱) *
            </label>
            <input type="number" id="b-payment-received" name="payment_received" step="0.01" min="0" required placeholder="0.00" style="width: 100%; font-size: 1.1rem; font-weight: 700;" oninput="calculateChange()">
          </div>

          <!-- Change Calculation Display -->
          <div style="display: flex; justify-content: space-between; align-items: baseline; background: #fff; padding: 0.65rem 0.75rem; border-radius: 6px; border: 1px solid #e5e7eb;">
            <span class="caption" style="font-weight: 600; text-transform: uppercase;">Change Due</span>
            <span class="tabular" style="font-size: 1.15rem; font-weight: 700; color: #111827;" id="b-change-display">₱0.00</span>
          </div>
          <!-- Warning uses visibility: hidden to prevent layout shift while typing -->
          <div id="b-payment-warning" class="caption" style="color: #dc2626; margin-top: 0.4rem; font-weight: 600; min-height: 1.25rem; visibility: hidden;">
            Payment Received is less than Total Cost. Amount must be fully settled.
          </div>
        </div>

        <div style="display: flex; justify-content: space-between; align-items: center;">
          <button type="button" class="btn ghost btn-sm" onclick="closeAddBillingModal()">Cancel</button>
          <button type="submit" class="btn primary btn-sm" id="b-submit-settle-btn">
            ✓ Settle &amp; Generate Receipt
          </button>
        </div>
      </form>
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

// Preserve search input across toggling Walk-in vs Reserved
function toggleBillingType(type) {
  currentBillingType = type;
  var label = document.getElementById('billing-search-label');
  var input = document.getElementById('billing-search-input');
  if (type === 'walkin') {
    label.textContent = 'Search Walk-in by Guest Customer Name';
    input.placeholder = 'Enter guest customer name...';
  } else {
    label.textContent = 'Search Reserved Booking by Appointment ID or Customer Name #CustomerID';
    input.placeholder = 'e.g. #101 or Adrian Mercer #2...';
  }
  // Typed search query is preserved across type toggle!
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
  if (container) {
    container.style.opacity = '0.6';
  }

  var fetchOpts = billingSearchAbortController ? { signal: billingSearchAbortController.signal } : {};

  fetch('/grooming/receptionist/billing/search-appointments?type=' + currentBillingType + '&q=' + encodeURIComponent(query || ''), fetchOpts)
    .then(function(res) { return res.json(); })
    .then(function(data) {
      if (container) container.style.opacity = '1';
      if (spinner) spinner.style.display = 'none';

      if (!data.ok || !data.appointments || data.appointments.length === 0) {
        if (container) {
          container.innerHTML = '<div style="padding: 1.5rem; text-align: center; color: #6b7280; font-size: 0.9rem; background: #f9fafb; border-radius: 6px;">' +
                                  'No eligible appointments found. Only appointments with finished services not yet settled (PENDING_PAYMENT) appear.' +
                                '</div>';
        }
        return;
      }
      var html = '';
      data.appointments.forEach(function(a) {
        html += '<div style="background: #f9fafb; border: 1px solid #e5e7eb; border-radius: 6px; padding: 0.75rem 1rem; display: flex; justify-content: space-between; align-items: center; transition: background 0.15s ease;" onmouseover="this.style.background=\'#f3f4f6\'" onmouseout="this.style.background=\'#f9fafb\'">' +
                  '<div>' +
                    '<div style="font-weight: 700; color: #111827; font-size: 0.95rem;">' +
                      '#' + a.appointment_id + ' — ' + escapeHtml(a.customer_display_name) +
                      (a.customer_id_display ? ' <span style="font-size: 0.75rem; color: #6b7280;">(#' + a.customer_id_display + ')</span>' : ' <span class="meta-label">Guest</span>') +
                    '</div>' +
                    '<div class="caption muted" style="margin-top: 0.15rem;">🐾 ' + escapeHtml(a.pets_summary) + ' • ✂️ ' + escapeHtml(a.services_summary) + '</div>' +
                  '</div>' +
                  '<div style="text-align: right;">' +
                    '<div style="font-weight: 700; color: #0e8a75; font-size: 1.05rem;">₱' + parseFloat(a.total_amount || 0).toFixed(2) + '</div>' +
                    '<button type="button" class="btn primary btn-sm" style="margin-top: 0.25rem;" onclick="loadAppointmentForBilling(' + a.appointment_id + ')">Select &rarr;</button>' +
                  '</div>' +
                '</div>';
      });
      if (container) container.innerHTML = html;
    })
    .catch(function(err) {
      if (err.name === 'AbortError') return;
      if (container) {
        container.style.opacity = '1';
        container.innerHTML = '<div style="padding: 1rem; text-align: center; color: #dc2626; font-size: 0.85rem;">Error searching appointments. Please try again.</div>';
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
      if (methodSel) {
        methodSel.value = 'cash';
      }
      var recInput = document.getElementById('b-payment-received');
      if (recInput) {
        recInput.value = '';
      }

      // Build breakdown table with per-service discount / Charge ₱0 controls
      var tbody = document.getElementById('billing-breakdown-tbody');
      var bHtml = '';
      currentBillingItems.forEach(function(it) {
        var sid = parseInt(it.service_id, 10);
        var origSub = parseFloat(it.subtotal || 0);
        var unitP = parseFloat(it.unit_price || 0);
        bHtml += '<tr data-billing-service-row="' + sid + '" data-original-subtotal="' + origSub.toFixed(2) + '" style="border-bottom: 1px solid #f3f4f6; vertical-align: top;">' +
                   '<td style="padding: 0.6rem 0.7rem;">' +
                     '<strong>' + escapeHtml(it.service_name) + '</strong>' +
                     (it.is_package ? ' <span class="meta-label">Package</span>' : '') +
                     '<div style="margin-top: 0.35rem; display: none;" data-reason-wrap="' + sid + '">' +
                       '<input type="text" name="adjustments[' + sid + '][reason]" maxlength="120" placeholder="Reason (optional, e.g. Promo / Complimentary)" style="width: 100%; font-size: 0.78rem; padding: 0.3rem 0.5rem;">' +
                     '</div>' +
                   '</td>' +
                   '<td class="tabular" style="padding: 0.6rem 0.5rem; text-align: center;">' + it.quantity + '</td>' +
                   '<td class="tabular" style="padding: 0.6rem 0.6rem; text-align: right;">' +
                     '<div>₱' + origSub.toFixed(2) + '</div>' +
                     '<div class="caption muted" style="font-size: 0.74rem;">₱' + unitP.toFixed(2) + '/ea</div>' +
                   '</td>' +
                   '<td style="padding: 0.6rem 0.7rem;">' +
                     '<div style="display: flex; gap: 0.35rem; align-items: center; flex-wrap: wrap;">' +
                       '<select name="adjustments[' + sid + '][mode]" data-adj-mode="' + sid + '" onchange="onServiceAdjustmentChange(' + sid + ')" style="font-size: 0.8rem; padding: 0.3rem 0.45rem; width: auto; min-width: 112px;">' +
                         '<option value="none">No Discount</option>' +
                         '<option value="fixed">₱ Off</option>' +
                         '<option value="percent">% Off</option>' +
                         '<option value="waive">Charge ₱0</option>' +
                       '</select>' +
                       '<input type="number" name="adjustments[' + sid + '][value]" data-adj-value="' + sid + '" step="0.01" min="0" placeholder="0.00" disabled oninput="recalculateBillingTotals()" style="font-size: 0.8rem; padding: 0.3rem 0.45rem; width: 78px;">' +
                       '<input type="hidden" name="adjustments[' + sid + '][charge_zero]" data-adj-zero="' + sid + '" value="0">' +
                       '<button type="button" class="btn ghost btn-sm" data-waive-btn="' + sid + '" onclick="toggleWaiveService(' + sid + ')" style="font-size: 0.76rem; padding: 0.28rem 0.5rem;">Charge ₱0</button>' +
                     '</div>' +
                   '</td>' +
                   '<td class="tabular" style="padding: 0.6rem 0.7rem; text-align: right; font-weight: 700;" data-net-subtotal="' + sid + '">' +
                     '₱' + origSub.toFixed(2) +
                   '</td>' +
                 '</tr>';
      });
      tbody.innerHTML = bHtml;

      recalculateBillingTotals();

      document.getElementById('billing-step-1').style.display = 'none';
      document.getElementById('billing-step-2').style.display = 'block';
    });
}

function backToBillingSelection() {
  document.getElementById('billing-step-1').style.display = 'block';
  document.getElementById('billing-step-2').style.display = 'none';
}

function onServiceAdjustmentChange(sid) {
  var modeEl = document.querySelector('[data-adj-mode="' + sid + '"]');
  var valEl = document.querySelector('[data-adj-value="' + sid + '"]');
  var zeroEl = document.querySelector('[data-adj-zero="' + sid + '"]');
  var btnEl = document.querySelector('[data-waive-btn="' + sid + '"]');
  var reasonWrap = document.querySelector('[data-reason-wrap="' + sid + '"]');
  if (!modeEl || !valEl || !zeroEl) return;

  var mode = modeEl.value;
  if (mode === 'waive') {
    zeroEl.value = '1';
    valEl.value = '';
    valEl.setAttribute('disabled', 'disabled');
    if (btnEl) {
      btnEl.textContent = 'Undo ₱0';
      btnEl.classList.remove('ghost');
      btnEl.classList.add('secondary');
    }
    if (reasonWrap) reasonWrap.style.display = 'block';
  } else if (mode === 'fixed' || mode === 'percent') {
    zeroEl.value = '0';
    valEl.removeAttribute('disabled');
    valEl.placeholder = mode === 'percent' ? '0%' : '0.00';
    if (btnEl) {
      btnEl.textContent = 'Charge ₱0';
      btnEl.classList.remove('secondary');
      btnEl.classList.add('ghost');
    }
    if (reasonWrap) reasonWrap.style.display = 'block';
  } else {
    zeroEl.value = '0';
    valEl.value = '';
    valEl.setAttribute('disabled', 'disabled');
    if (btnEl) {
      btnEl.textContent = 'Charge ₱0';
      btnEl.classList.remove('secondary');
      btnEl.classList.add('ghost');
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
  var errorMsg = '';

  var rows = document.querySelectorAll('[data-billing-service-row]');
  rows.forEach(function(row) {
    var sid = row.getAttribute('data-billing-service-row');
    var origSub = parseFloat(row.getAttribute('data-original-subtotal') || '0') || 0;
    var modeEl = document.querySelector('[data-adj-mode="' + sid + '"]');
    var valEl = document.querySelector('[data-adj-value="' + sid + '"]');
    var netCell = document.querySelector('[data-net-subtotal="' + sid + '"]');
    var mode = modeEl ? modeEl.value : 'none';
    var rawVal = valEl ? parseFloat(valEl.value) : 0;
    if (isNaN(rawVal)) rawVal = 0;

    var disc = 0.0;
    var waived = false;

    if (mode === 'waive') {
      disc = origSub;
      waived = true;
    } else if (mode === 'fixed') {
      if (rawVal < 0) {
        errorMsg = 'Discount amounts cannot be negative.';
      } else if (rawVal - origSub > 0.005) {
        errorMsg = 'A service discount cannot exceed its base subtotal (₱' + origSub.toFixed(2) + ').';
        disc = origSub;
      } else {
        disc = Math.round(rawVal * 100) / 100;
        if (disc >= origSub && origSub > 0) waived = true;
      }
    } else if (mode === 'percent') {
      if (rawVal < 0 || rawVal > 100) {
        errorMsg = 'Percentage discounts must be between 0% and 100%.';
      } else {
        disc = Math.round((origSub * (rawVal / 100.0)) * 100) / 100;
        if (rawVal >= 100 || (disc >= origSub && origSub > 0)) {
          disc = origSub;
          waived = true;
        }
      }
    }

    var net = Math.max(0, Math.round((origSub - disc) * 100) / 100);
    origSum += origSub;
    discSum += disc;

    if (netCell) {
      if (waived) {
        netCell.innerHTML = '<span style="color: #059669;">₱0.00</span><div class="caption" style="color: #059669; font-weight: 600;">Waived</div>';
      } else if (disc > 0) {
        netCell.innerHTML = '<div>₱' + net.toFixed(2) + '</div><div class="caption" style="color: #059669;">-₱' + disc.toFixed(2) + '</div>';
      } else {
        netCell.textContent = '₱' + net.toFixed(2);
      }
    }
  });

  origSum = Math.round(origSum * 100) / 100;
  discSum = Math.round(discSum * 100) / 100;
  currentOriginalTotal = origSum;
  currentTotalAmount = Math.max(0, Math.round((origSum - discSum) * 100) / 100);
  billingHasAdjustmentError = errorMsg !== '';

  var errEl = document.getElementById('b-adjustment-error');
  if (errEl) {
    errEl.textContent = errorMsg;
    errEl.style.display = errorMsg ? 'block' : 'none';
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
  if (currentTotalAmount <= 0) {
    if (waivedOpt) waivedOpt.hidden = false;
    if (methodSel) methodSel.value = 'waived';
    if (recInput && (recInput.value === '' || parseFloat(recInput.value) > 0)) {
      recInput.value = '0.00';
    }
  } else {
    if (waivedOpt) waivedOpt.hidden = true;
    if (methodSel && methodSel.value === 'waived') methodSel.value = 'cash';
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
      submitBtn.textContent = '✓ Settle & Generate Receipt (₱0.00)';
    }
    return;
  }

  if (submitBtn) {
    submitBtn.textContent = '✓ Settle & Generate Receipt';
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

// Dialog backdrop click closing and double-submission protection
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
      if (settleForm._submitting) {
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

  // Support deep link /grooming/receptionist/billing?bill={id} from Service Invoice page
  try {
    var params = new URLSearchParams(window.location.search);
    var billId = parseInt(params.get('bill') || '0', 10);
    if (billId > 0) {
      startBillingForAppointment(billId);
    }
  } catch (e) {}
});
</script>

