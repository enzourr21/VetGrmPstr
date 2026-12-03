<?php
$title = $title ?? 'Records · Grooming Services Receptionist';
$recList = $records ?? [];
?>

<style>
  /* Grooming Session Details Modal — Spacious, Clean, Sticky Header/Footer */
  .gr-rd-backdrop {
    position: fixed;
    inset: 0;
    background: rgba(15, 23, 42, 0.48);
    backdrop-filter: blur(3px);
    -webkit-backdrop-filter: blur(3px);
    z-index: 9999;
    display: none;
    align-items: center;
    justify-content: center;
    padding: 1.25rem;
  }
  .gr-rd-dialog {
    width: min(94vw, 880px);
    max-width: 880px;
    max-height: 90vh;
    background: var(--surface, #ffffff);
    color: var(--ink, #111827);
    border: 1px solid var(--line-strong, #d1d5db);
    border-radius: var(--radius-lg, 16px);
    box-shadow: 0 24px 48px -12px rgba(15, 23, 42, 0.24);
    display: flex;
    flex-direction: column;
    overflow: hidden;
  }
  .gr-rd-header {
    display: flex;
    justify-content: space-between;
    align-items: flex-start;
    gap: 1.25rem;
    padding: 1.3rem 1.75rem 1.1rem 1.75rem;
    border-bottom: 1px solid var(--line, #e5e7eb);
    background: var(--surface, #ffffff);
    flex-shrink: 0;
  }
  .gr-rd-header-title-row {
    display: flex;
    align-items: center;
    flex-wrap: wrap;
    gap: 0.6rem;
  }
  .gr-rd-header-right {
    display: flex;
    align-items: center;
    gap: 1rem;
    flex-shrink: 0;
  }
  .gr-rd-header-total {
    text-align: right;
  }
  .gr-rd-header-total-val {
    font-size: 1.25rem;
    font-weight: 800;
    color: var(--brand, #0e8a75);
    line-height: 1.15;
  }
  .gr-rd-body {
    flex: 1 1 auto;
    overflow-y: auto;
    padding: 1.5rem 1.75rem;
  }
  .gr-rd-section + .gr-rd-section {
    margin-top: 1.5rem;
    padding-top: 1.4rem;
    border-top: 1px solid var(--line, #e5e7eb);
  }
  .gr-rd-section-heading {
    margin: 0 0 0.9rem 0;
    font-size: 0.74rem;
    font-weight: 700;
    letter-spacing: 0.06em;
    text-transform: uppercase;
    color: var(--muted, #6b7280);
  }
  .gr-rd-kv-grid {
    display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr));
    gap: 0.95rem 2rem;
  }
  .gr-rd-kv {
    min-width: 0;
  }
  .gr-rd-kv-label {
    font-size: 0.76rem;
    font-weight: 600;
    color: var(--muted, #6b7280);
    margin-bottom: 0.2rem;
  }
  .gr-rd-kv-value {
    font-size: 0.94rem;
    font-weight: 600;
    color: var(--ink, #111827);
    overflow-wrap: anywhere;
    line-height: 1.4;
  }
  .gr-rd-kv-value.is-muted {
    font-weight: 400;
    color: var(--muted, #6b7280);
  }
  .gr-rd-split-grid {
    display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr));
    gap: 1.5rem 2rem;
  }
  .gr-rd-list {
    list-style: none;
    margin: 0;
    padding: 0;
    display: flex;
    flex-direction: column;
    gap: 0.55rem;
  }
  .gr-rd-list-item {
    display: flex;
    align-items: baseline;
    gap: 0.55rem;
    font-size: 0.92rem;
    line-height: 1.45;
    min-width: 0;
    overflow-wrap: anywhere;
  }
  .gr-rd-bullet {
    width: 6px;
    height: 6px;
    border-radius: 999px;
    background: var(--brand, #0e8a75);
    flex-shrink: 0;
    transform: translateY(-2px);
  }
  .gr-rd-table-wrap {
    overflow-x: auto;
    width: 100%;
    margin-bottom: 1.1rem;
  }
  .gr-rd-table {
    width: 100%;
    border-collapse: collapse;
    font-size: 0.9rem;
    margin: 0;
  }
  .gr-rd-table thead th {
    padding: 0.55rem 0.65rem;
    font-size: 0.73rem;
    font-weight: 700;
    letter-spacing: 0.04em;
    text-transform: uppercase;
    color: var(--muted, #6b7280);
    border-bottom: 1.5px solid var(--line, #e5e7eb);
    text-align: left;
  }
  .gr-rd-table tbody td {
    padding: 0.72rem 0.65rem;
    border-bottom: 1px solid var(--line, #f1f5f9);
    vertical-align: top;
    overflow-wrap: anywhere;
  }
  .gr-rd-table tbody tr:last-child td {
    border-bottom: none;
  }
  .gr-rd-payment-band {
    display: grid;
    grid-template-columns: minmax(0, 1.1fr) minmax(0, 0.9fr);
    gap: 1rem 2rem;
    padding: 1rem 1.15rem;
    border-radius: 10px;
    background: var(--surface-alt, #f9fafb);
    align-items: start;
  }
  .gr-rd-pay-meta {
    display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr));
    gap: 0.75rem 1.25rem;
  }
  .gr-rd-totals {
    display: flex;
    flex-direction: column;
    gap: 0.38rem;
  }
  .gr-rd-total-row {
    display: flex;
    justify-content: space-between;
    align-items: baseline;
    gap: 1rem;
    font-size: 0.88rem;
  }
  .gr-rd-total-grand {
    margin-top: 0.25rem;
    padding-top: 0.55rem;
    border-top: 1px solid var(--line-strong, #d1d5db);
    font-size: 1.12rem;
    font-weight: 800;
  }
  .gr-rd-footer {
    display: flex;
    justify-content: space-between;
    align-items: center;
    flex-wrap: wrap;
    gap: 0.75rem;
    padding: 1rem 1.75rem;
    border-top: 1px solid var(--line, #e5e7eb);
    background: var(--surface-alt, #f9fafb);
    flex-shrink: 0;
  }
  @media (max-width: 720px) {
    .gr-rd-backdrop {
      padding: 0.65rem;
    }
    .gr-rd-dialog {
      width: 100%;
      max-height: 94vh;
    }
    .gr-rd-header,
    .gr-rd-body,
    .gr-rd-footer {
      padding-left: 1.1rem;
      padding-right: 1.1rem;
    }
    .gr-rd-header-total {
      display: none;
    }
    .gr-rd-kv-grid,
    .gr-rd-split-grid,
    .gr-rd-payment-band {
      grid-template-columns: 1fr;
    }
  }
</style>

<div class="page-head" style="margin-bottom: 1.5rem;">
  <div>
    <p class="eyebrow">Grooming Services Workspace</p>
    <h1>Records</h1>
    <p class="muted">Read-only transaction log of completed and settled grooming sessions and payment receipts.</p>
  </div>
</div>

<!-- Records Table (Read-Only) -->
<section class="card" style="padding: 1.5rem;">
  <div style="display: flex; justify-content: space-between; align-items: baseline; margin-bottom: 1rem;">
    <div>
      <h2 style="margin: 0; font-size: 1.25rem;">Completed Grooming Session Records</h2>
      <p class="caption muted" style="margin: 0.2rem 0 0 0;">
        Showing settled grooming sessions with paid receipts. Click any row to view full read-only details.
      </p>
    </div>
    <span class="caption muted"><?= count($recList) ?> records</span>
  </div>

  <?php if (empty($recList)): ?>
    <div class="empty" style="padding: 2.5rem 1rem; text-align: center;">
      <div style="font-size: 2.25rem; margin-bottom: 0.5rem;" aria-hidden="true">📋</div>
      <h3 style="margin: 0 0 0.35rem 0; font-size: 1.1rem; color: var(--color-text, #111827);">No Settled Records Yet</h3>
      <p class="muted" style="margin: 0; font-size: 0.9rem;">Completed grooming sessions will appear here once payment has been settled in Billing.</p>
    </div>
  <?php else: ?>
    <div style="overflow-x: auto; width: 100%;">
      <table style="width: 100%; border-collapse: collapse;">
        <thead>
          <tr style="border-bottom: 1px solid var(--color-border, #e5e7eb); text-align: left; background: var(--color-bg-subtle, #f9fafb);">
            <th style="padding: 0.65rem 1rem; font-size: 0.75rem; font-weight: 600; text-transform: uppercase;">Appt #</th>
            <th style="padding: 0.65rem 1rem; font-size: 0.75rem; font-weight: 600; text-transform: uppercase;">Booking Date</th>
            <th style="padding: 0.65rem 1rem; font-size: 0.75rem; font-weight: 600; text-transform: uppercase;">Appointment Schedule</th>
            <th style="padding: 0.65rem 1rem; font-size: 0.75rem; font-weight: 600; text-transform: uppercase;">Customer</th>
            <th style="padding: 0.65rem 1rem; font-size: 0.75rem; font-weight: 600; text-transform: uppercase;">Pets</th>
            <th style="padding: 0.65rem 1rem; font-size: 0.75rem; font-weight: 600; text-transform: uppercase;">Services</th>
            <th style="padding: 0.65rem 1rem; font-size: 0.75rem; font-weight: 600; text-transform: uppercase; text-align: right;">Total Cost</th>
            <th style="padding: 0.65rem 1rem; font-size: 0.75rem; font-weight: 600; text-transform: uppercase; text-align: center;">Status</th>
            <th style="padding: 0.65rem 1rem; font-size: 0.75rem; font-weight: 600; text-transform: uppercase; text-align: right;">Action</th>
          </tr>
        </thead>
        <tbody>
          <?php foreach ($recList as $r): ?>
            <?php
            $isPaid = ($r['invoice_status'] ?? '') === 'paid';
            $isPendingPay = !empty($r['is_pending_payment']);
            $stText = $isPaid ? 'Completed' : ($isPendingPay ? 'Pending Payment' : $r['display_status']);
            $stBadge = $isPaid ? 'ok' : ($isPendingPay ? 'warn' : $r['status_badge_class']);
            ?>
            <tr style="border-bottom: 1px solid var(--color-border, #f3f4f6); cursor: pointer;" onclick="openRecordDetailModal(<?= (int)$r['appointment_id'] ?>)" onmouseover="this.style.background='var(--color-bg-subtle, #f9fafb)'" onmouseout="this.style.background='transparent'">
              <td style="padding: 0.75rem 1rem; font-weight: 700; color: var(--brand, #0e8a75);">
                #<?= (int)$r['appointment_id'] ?>
              </td>
              <td style="padding: 0.75rem 1rem; font-size: 0.85rem; color: var(--color-text, #4b5563);">
                <?= !empty($r['created_at']) ? date('M j, Y', strtotime((string)$r['created_at'])) : date('M j, Y', strtotime((string)$r['preferred_date'])) ?>
              </td>
              <td style="padding: 0.75rem 1rem;">
                <div style="font-weight: 600; color: var(--color-text, #111827);">
                  <?= e($r['formatted_date']) ?>
                </div>
                <div class="caption muted">🕒 <?= e($r['time_coverage']) ?></div>
              </td>
              <td style="padding: 0.75rem 1rem;">
                <div style="font-weight: 600; color: var(--color-text, #111827);">
                  <?= e($r['customer_display_name']) ?>
                  <?php if (!empty($r['customer_id_display'])): ?>
                    <span class="caption muted">(#<?= (int)$r['customer_id_display'] ?>)</span>
                  <?php else: ?>
                    <span class="meta-label">Guest</span>
                  <?php endif; ?>
                </div>
              </td>
              <td style="padding: 0.75rem 1rem; font-size: 0.85rem; color: var(--color-text, #374151);">
                🐾 <?= e($r['pets_summary']) ?>
              </td>
              <td style="padding: 0.75rem 1rem; font-size: 0.85rem; color: var(--color-text, #4b5563);">
                <?= e($r['services_summary']) ?>
              </td>
              <td style="padding: 0.75rem 1rem; text-align: right; font-weight: 700; color: #0e8a75; font-size: 0.95rem;">
                ₱<?= number_format((float)($r['total_amount'] ?? 0), 2) ?>
              </td>
              <td style="padding: 0.75rem 1rem; text-align: center;">
                <span class="status <?= $stBadge ?>">
                  <?= e($stText) ?>
                </span>
              </td>
              <td style="padding: 0.75rem 1rem; text-align: right;">
                <div style="display: flex; justify-content: flex-end; gap: 0.35rem; flex-wrap: wrap;">
                  <a href="/grooming/receptionist/billing/appointments/<?= (int)$r['appointment_id'] ?>/receipt" class="btn ghost btn-sm" onclick="event.stopPropagation();">
                    Receipt
                  </a>
                  <button type="button" class="btn ghost btn-sm" onclick="event.stopPropagation(); openRecordDetailModal(<?= (int)$r['appointment_id'] ?>)">
                    Details &rarr;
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

<!-- ========================================================================= -->
<!-- MODAL: READ-ONLY GROOMING SESSION DETAILS VIEWER                          -->
<!-- ========================================================================= -->
<div id="record-detail-modal" class="gr-rd-backdrop" role="dialog" aria-modal="true" aria-labelledby="rd-modal-title" hidden>
  <div class="gr-rd-dialog" id="record-detail-dialog">
    <!-- Sticky Header -->
    <div class="gr-rd-header">
      <div style="min-width: 0;">
        <div class="gr-rd-header-title-row">
          <h2 style="margin: 0; font-size: 1.3rem; line-height: 1.2;" id="rd-modal-title">Grooming Session #---</h2>
          <span id="rd-status" class="status ok">Completed</span>
          <span id="rd-invoice-ref" class="caption muted tabular" style="font-weight: 600;"></span>
        </div>
        <p class="caption muted" style="margin: 0.25rem 0 0 0;">Read-only grooming session and billing record.</p>
      </div>
      <div class="gr-rd-header-right">
        <div class="gr-rd-header-total">
          <div class="caption muted" style="font-size: 0.72rem; text-transform: uppercase; font-weight: 600;">Total Paid</div>
          <div class="gr-rd-header-total-val tabular" id="rd-header-total">₱0.00</div>
        </div>
        <button type="button" class="btn ghost btn-sm" id="rd-close-x-btn" onclick="closeRecordDetailModal()" aria-label="Close session details" style="font-size: 1.2rem; line-height: 1; padding: 0.35rem 0.6rem;">&times;</button>
      </div>
    </div>

    <!-- Independently Scrollable Body -->
    <div class="gr-rd-body">
      <!-- 1. Appointment Information -->
      <section class="gr-rd-section" aria-labelledby="rd-sec-appt">
        <h3 id="rd-sec-appt" class="gr-rd-section-heading">Appointment Information</h3>
        <div class="gr-rd-kv-grid">
          <div class="gr-rd-kv">
            <div class="gr-rd-kv-label">Customer</div>
            <div class="gr-rd-kv-value" id="rd-customer-name">---</div>
          </div>
          <div class="gr-rd-kv">
            <div class="gr-rd-kv-label">Contact Phone</div>
            <div class="gr-rd-kv-value" id="rd-customer-phone">Not provided</div>
          </div>
          <div class="gr-rd-kv">
            <div class="gr-rd-kv-label">Scheduled Session</div>
            <div class="gr-rd-kv-value tabular" id="rd-sched-time">---</div>
          </div>
          <div class="gr-rd-kv">
            <div class="gr-rd-kv-label">Completed At</div>
            <div class="gr-rd-kv-value tabular" id="rd-completion-time">---</div>
          </div>
          <div class="gr-rd-kv">
            <div class="gr-rd-kv-label">Booking Date</div>
            <div class="gr-rd-kv-value tabular" id="rd-booking-date">---</div>
          </div>
          <div class="gr-rd-kv">
            <div class="gr-rd-kv-label">Appointment ID</div>
            <div class="gr-rd-kv-value tabular" id="rd-appt-id">#---</div>
          </div>
        </div>
      </section>

      <!-- 2. Registered Pets & 3. Services & Packages -->
      <section class="gr-rd-section" aria-label="Pets and Services">
        <div class="gr-rd-split-grid">
          <div>
            <h3 id="rd-sec-pets" class="gr-rd-section-heading">Registered Pets</h3>
            <ul id="rd-pets-container" class="gr-rd-list">
              <!-- Injected via JS -->
            </ul>
          </div>
          <div>
            <h3 id="rd-sec-services" class="gr-rd-section-heading">Services &amp; Packages</h3>
            <ul id="rd-services-container" class="gr-rd-list">
              <!-- Injected via JS -->
            </ul>
          </div>
        </div>
      </section>

      <!-- 4. Billing & Payment Settlement -->
      <section class="gr-rd-section" aria-labelledby="rd-sec-billing">
        <h3 id="rd-sec-billing" class="gr-rd-section-heading">Billing &amp; Payment Settlement</h3>

        <div class="gr-rd-table-wrap">
          <table class="gr-rd-table">
            <thead>
              <tr>
                <th>Item</th>
                <th style="text-align: center;">Qty</th>
                <th style="text-align: right;">Unit Price</th>
                <th style="text-align: right;">Subtotal</th>
              </tr>
            </thead>
            <tbody id="rd-breakdown-tbody">
              <!-- Breakdown items -->
            </tbody>
          </table>
        </div>

        <div class="gr-rd-payment-band">
          <div class="gr-rd-pay-meta">
            <div class="gr-rd-kv">
              <div class="gr-rd-kv-label">Payment Method</div>
              <div class="gr-rd-kv-value" id="rd-payment-method">Cash</div>
            </div>
            <div class="gr-rd-kv">
              <div class="gr-rd-kv-label">Payment Received</div>
              <div class="gr-rd-kv-value tabular" id="rd-payment-received">₱0.00</div>
            </div>
            <div class="gr-rd-kv">
              <div class="gr-rd-kv-label">Change Given</div>
              <div class="gr-rd-kv-value tabular" id="rd-change">₱0.00</div>
            </div>
          </div>

          <div class="gr-rd-totals">
            <div class="gr-rd-total-row" id="rd-original-subtotal-row" style="display: none;">
              <span class="muted">Original Subtotal</span>
              <span class="tabular" id="rd-original-subtotal">₱0.00</span>
            </div>
            <div class="gr-rd-total-row" id="rd-discount-total-row" style="display: none; color: #059669; font-weight: 600;">
              <span>Discounts / Waivers</span>
              <span class="tabular" id="rd-discount-total">-₱0.00</span>
            </div>
            <div class="gr-rd-total-row gr-rd-total-grand">
              <span>Total Settled</span>
              <span class="tabular" style="color: var(--brand, #0e8a75);" id="rd-total-cost">₱0.00</span>
            </div>
          </div>
        </div>
      </section>

      <!-- 5. Staff Processing -->
      <section class="gr-rd-section" aria-labelledby="rd-sec-staff">
        <h3 id="rd-sec-staff" class="gr-rd-section-heading">Staff Processing</h3>
        <div class="gr-rd-kv-grid">
          <div class="gr-rd-kv">
            <div class="gr-rd-kv-label">Grooming Staff</div>
            <div class="gr-rd-kv-value" id="rd-groomer-staff">Not recorded</div>
          </div>
          <div class="gr-rd-kv">
            <div class="gr-rd-kv-label">Billing Processed By</div>
            <div class="gr-rd-kv-value" id="rd-billing-staff">Grooming Receptionist</div>
          </div>
        </div>
      </section>
    </div>

    <!-- Sticky Footer -->
    <div class="gr-rd-footer">
      <a href="#" id="rd-receipt-link" class="btn primary btn-sm" style="display: none;">View / Print Receipt</a>
      <button type="button" class="btn ghost btn-sm" onclick="closeRecordDetailModal()" style="margin-left: auto;">Close</button>
    </div>
  </div>
</div>

<script>
function formatPaymentMethodLabel(raw, isPaid, total) {
  var m = String(raw || '').trim().toLowerCase();
  if (m === 'cash') return 'Cash';
  if (m === 'gcash') return 'GCash';
  if (m === 'maya') return 'Maya';
  if (m === 'other') return 'Other / Card';
  if (m === 'waived' || m === 'complimentary') return 'Waived (₱0.00)';
  if (!isPaid) return 'Unpaid';
  return total <= 0 ? 'Waived (₱0.00)' : 'Cash';
}

function openRecordDetailModal(id) {
  fetch('/grooming/receptionist/records/' + id)
    .then(function(res) { return res.json(); })
    .then(function(data) {
      if (!data.ok || !data.record) {
        alert(data.error || 'Failed to load record details.');
        return;
      }
      var r = data.record;
      document.getElementById('rd-modal-title').textContent = 'Grooming Session #' + r.appointment_id;
      document.getElementById('rd-appt-id').textContent = '#' + r.appointment_id;

      var invRefEl = document.getElementById('rd-invoice-ref');
      if (invRefEl) {
        invRefEl.textContent = r.invoice_id ? ('#INV-' + r.invoice_id) : '';
      }

      var isPaid = r.invoice_status === 'paid';
      var isPendingPay = r.is_pending_payment;
      var stLabel = isPaid ? 'Completed' : (isPendingPay ? 'Pending Payment' : r.display_status);
      var stClass = isPaid ? 'ok' : (isPendingPay ? 'warn' : r.status_badge_class);
      var stEl = document.getElementById('rd-status');
      stEl.textContent = stLabel;
      stEl.className = 'status ' + stClass;

      document.getElementById('rd-booking-date').textContent = r.created_at ? r.created_at.substring(0, 10) : (r.preferred_date || '—');
      document.getElementById('rd-sched-time').textContent = r.formatted_date + (r.time_coverage ? ' · ' + r.time_coverage : '');
      document.getElementById('rd-customer-name').textContent = r.customer_display_name + (r.customer_id_display ? ' (#' + r.customer_id_display + ')' : ' · Guest');

      var phoneEl = document.getElementById('rd-customer-phone');
      if (r.customer_phone && String(r.customer_phone).trim() !== '') {
        phoneEl.textContent = r.customer_phone;
        phoneEl.classList.remove('is-muted');
      } else {
        phoneEl.textContent = 'Not provided';
        phoneEl.classList.add('is-muted');
      }

      var compEl = document.getElementById('rd-completion-time');
      if (r.appointment_end && String(r.appointment_end).trim() !== '') {
        compEl.textContent = r.appointment_end;
        compEl.classList.remove('is-muted');
      } else {
        compEl.textContent = 'Not recorded';
        compEl.classList.add('is-muted');
      }

      // Grooming staff (neutral empty state when unassigned/unrecorded)
      var groomerEl = document.getElementById('rd-groomer-staff');
      var groomerText = String(r.assigned_employee_display || '').trim();
      if (groomerText !== '' && groomerText.toLowerCase() !== 'no participants yet') {
        groomerEl.textContent = groomerText;
        groomerEl.classList.remove('is-muted');
      } else {
        groomerEl.textContent = 'No groomer recorded';
        groomerEl.classList.add('is-muted');
      }

      // Pets rendering
      var petsContainer = document.getElementById('rd-pets-container');
      var pHtml = '';
      if (r.pet_items && r.pet_items.length > 0) {
        r.pet_items.forEach(function(p) {
          var meta = [p.species, p.breed].filter(Boolean).join(' · ');
          pHtml += '<li class="gr-rd-list-item">' +
                     '<span class="gr-rd-bullet" aria-hidden="true"></span>' +
                     '<span><strong>' + escapeHtml(p.name) + '</strong>' + (meta ? ' <span class="muted">(' + escapeHtml(meta) + ')</span>' : '') + '</span>' +
                   '</li>';
        });
      } else if (r.pets_summary) {
        pHtml = '<li class="gr-rd-list-item"><span class="gr-rd-bullet" aria-hidden="true"></span><span>' + escapeHtml(r.pets_summary) + '</span></li>';
      } else {
        pHtml = '<li class="gr-rd-list-item muted">No pet details recorded</li>';
      }
      petsContainer.innerHTML = pHtml;

      // Services rendering
      var svcsContainer = document.getElementById('rd-services-container');
      var sHtml = '';
      if (r.service_list && r.service_list.length > 0) {
        r.service_list.forEach(function(s) {
          sHtml += '<li class="gr-rd-list-item"><span class="gr-rd-bullet" aria-hidden="true"></span><span>' + escapeHtml(s) + '</span></li>';
        });
      } else if (r.services_summary) {
        sHtml = '<li class="gr-rd-list-item"><span class="gr-rd-bullet" aria-hidden="true"></span><span>' + escapeHtml(r.services_summary) + '</span></li>';
      } else {
        sHtml = '<li class="gr-rd-list-item muted">No services recorded</li>';
      }
      svcsContainer.innerHTML = sHtml;

      // Billing Breakdown table
      var bTbody = document.getElementById('rd-breakdown-tbody');
      var bHtml = '';
      if (r.billing_breakdown && r.billing_breakdown.items && r.billing_breakdown.items.length > 0) {
        r.billing_breakdown.items.forEach(function(it) {
          var disc = parseFloat(it.discount_amount || 0);
          var discLabel = it.waived
            ? ' <span class="status ok" style="font-size:0.7rem;">Waived ₱0</span>'
            : (disc > 0 ? ' <span class="caption" style="color:#059669; font-weight:600;">(-₱' + disc.toFixed(2) + ')</span>' : '');
          var reasonNote = it.reason ? '<div class="caption muted" style="margin-top:0.15rem;">Note: ' + escapeHtml(it.reason) + '</div>' : '';
          bHtml += '<tr>' +
                     '<td><strong>' + escapeHtml(it.service_name) + '</strong>' + discLabel + reasonNote + '</td>' +
                     '<td class="tabular" style="text-align: center;">' + it.quantity + '</td>' +
                     '<td class="tabular" style="text-align: right;">₱' + parseFloat(it.unit_price).toFixed(2) + '</td>' +
                     '<td class="tabular" style="text-align: right; font-weight: 700;">₱' + parseFloat(it.subtotal).toFixed(2) + '</td>' +
                   '</tr>';
        });
      } else {
        bHtml = '<tr><td colspan="4" class="muted" style="text-align:center;">No itemized billing lines recorded.</td></tr>';
      }
      bTbody.innerHTML = bHtml;

      var bMeta = r.billing_meta || {};
      var recTotal = parseFloat(r.total_amount || 0);
      var origTotal = (r.billing_breakdown && typeof r.billing_breakdown.original_total !== 'undefined')
        ? parseFloat(r.billing_breakdown.original_total)
        : (typeof bMeta.original_subtotal !== 'undefined' ? parseFloat(bMeta.original_subtotal) : recTotal);
      var discTotal = (r.billing_breakdown && typeof r.billing_breakdown.discount_total !== 'undefined')
        ? parseFloat(r.billing_breakdown.discount_total)
        : (typeof bMeta.discount_total !== 'undefined' ? parseFloat(bMeta.discount_total) : 0);

      var origRow = document.getElementById('rd-original-subtotal-row');
      var discRow = document.getElementById('rd-discount-total-row');
      if (discTotal > 0) {
        if (origRow) origRow.style.display = 'flex';
        if (discRow) discRow.style.display = 'flex';
        document.getElementById('rd-original-subtotal').textContent = '₱' + origTotal.toFixed(2);
        document.getElementById('rd-discount-total').textContent = '-₱' + discTotal.toFixed(2);
      } else {
        if (origRow) origRow.style.display = 'none';
        if (discRow) discRow.style.display = 'none';
      }

      var recReceived = (typeof bMeta.payment_received !== 'undefined')
        ? parseFloat(bMeta.payment_received)
        : (r.payment_amount ? parseFloat(r.payment_amount) : (isPaid ? recTotal : null));
      var recChange = (typeof bMeta.change !== 'undefined')
        ? parseFloat(bMeta.change)
        : (isPaid ? 0 : null);

      document.getElementById('rd-total-cost').textContent = '₱' + recTotal.toFixed(2);
      var hdrTotal = document.getElementById('rd-header-total');
      if (hdrTotal) hdrTotal.textContent = '₱' + recTotal.toFixed(2);
      document.getElementById('rd-payment-method').textContent = formatPaymentMethodLabel(r.payment_method, isPaid, recTotal);
      document.getElementById('rd-payment-received').textContent = recReceived !== null ? '₱' + recReceived.toFixed(2) : '—';
      document.getElementById('rd-change').textContent = recChange !== null ? '₱' + recChange.toFixed(2) : '—';

      var billedByEl = document.getElementById('rd-billing-staff');
      billedByEl.textContent = (r.billed_by_name && String(r.billed_by_name).trim() !== '')
        ? r.billed_by_name
        : 'Grooming Receptionist';

      var recLink = document.getElementById('rd-receipt-link');
      if (recLink) {
        if (r.receipt_url) {
          recLink.href = r.receipt_url;
          recLink.textContent = isPaid ? 'View / Print Receipt' : 'View / Print Invoice';
          recLink.style.display = 'inline-flex';
        } else {
          recLink.style.display = 'none';
        }
      }

      var modal = document.getElementById('record-detail-modal');
      modal.style.display = 'flex';
      modal.removeAttribute('hidden');
      document.body.classList.add('has-modal-open');
      var bodyEl = modal.querySelector('.gr-rd-body');
      if (bodyEl) bodyEl.scrollTop = 0;
    });
}

function closeRecordDetailModal() {
  var modal = document.getElementById('record-detail-modal');
  if (!modal) return;
  modal.style.display = 'none';
  modal.setAttribute('hidden', '');
  document.body.classList.remove('has-modal-open');
}

function escapeHtml(str) {
  return String(str || '').replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
}

document.addEventListener('DOMContentLoaded', function() {
  var modal = document.getElementById('record-detail-modal');
  if (!modal) return;
  var mouseDownOnBackdrop = false;
  modal.addEventListener('mousedown', function(e) {
    mouseDownOnBackdrop = (e.target === modal);
  });
  modal.addEventListener('click', function(e) {
    if (e.target === modal && mouseDownOnBackdrop) {
      closeRecordDetailModal();
    }
    mouseDownOnBackdrop = false;
  });
  document.addEventListener('keydown', function(e) {
    if (e.key === 'Escape' && !modal.hasAttribute('hidden')) {
      closeRecordDetailModal();
    }
  });
});
</script>

