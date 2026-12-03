<?php
/**
 * Shared Top-Layer Printable Official Receipt Modal for Grooming Services Receptionist
 * Included by billing.php and records.php.
 */
?>
<style>
  dialog#grooming-receipt-modal.gr-rcpt-dialog {
    width: min(94vw, 820px);
    max-width: 820px;
    max-height: 90vh;
    margin: auto;
    padding: 0;
    background: var(--surface, #ffffff);
    color: var(--ink, #111827);
    border: 1px solid var(--line-strong, #d1d5db);
    border-radius: var(--radius-lg, 16px);
    box-shadow: 0 24px 48px -12px rgba(15, 23, 42, 0.24);
    overflow: hidden;
  }
  dialog#grooming-receipt-modal.gr-rcpt-dialog::backdrop {
    background: rgba(15, 23, 42, 0.48);
    backdrop-filter: blur(3px);
    -webkit-backdrop-filter: blur(3px);
  }
  .gr-rcpt-shell {
    display: flex;
    flex-direction: column;
    max-height: 90vh;
    width: 100%;
  }
  .gr-rcpt-modal-head {
    display: flex;
    justify-content: space-between;
    align-items: center;
    gap: 1rem;
    padding: 1rem 1.5rem;
    border-bottom: 1px solid var(--line, #e5e7eb);
    background: var(--surface, #ffffff);
    flex-shrink: 0;
  }
  .gr-rcpt-close-btn {
    border: none !important;
    background: transparent;
    box-shadow: none !important;
    color: var(--muted, #6b7280);
    font-size: 1.4rem;
    line-height: 1;
    width: 34px;
    height: 34px;
    border-radius: 8px;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    cursor: pointer;
    flex-shrink: 0;
    transition: background-color 0.15s ease, color 0.15s ease;
  }
  .gr-rcpt-close-btn:hover {
    background: var(--surface-alt, #f3f4f6);
    color: var(--ink, #111827);
  }
  .gr-rcpt-modal-body {
    flex: 1 1 auto;
    overflow-y: auto;
    padding: 1.5rem 1.75rem;
  }
  .gr-rcpt-modal-foot {
    display: flex;
    justify-content: flex-end;
    align-items: center;
    gap: 0.65rem;
    padding: 1rem 1.5rem;
    border-top: 1px solid var(--line, #e5e7eb);
    background: var(--surface-alt, #f9fafb);
    flex-shrink: 0;
  }

  /* Receipt Sheet Layout (used both in modal and in print portal) */
  .gr-rcpt-sheet {
    color: var(--ink, #111827);
  }
  .gr-rcpt-sheet-head {
    display: flex;
    justify-content: space-between;
    align-items: flex-start;
    gap: 1.25rem;
    flex-wrap: wrap;
    padding-bottom: 1.2rem;
    border-bottom: 1.5px solid var(--line, #e5e7eb);
    margin-bottom: 1.35rem;
  }
  .gr-rcpt-brand {
    display: flex;
    align-items: flex-start;
    gap: 0.85rem;
  }
  .gr-rcpt-emblem {
    width: 42px;
    height: 42px;
    flex-shrink: 0;
    border-radius: 10px;
    object-fit: contain;
  }
  .gr-rcpt-doc-meta {
    text-align: right;
  }
  .gr-rcpt-meta-grid {
    display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr));
    gap: 1rem;
    margin-bottom: 1.4rem;
  }
  .gr-rcpt-meta-box {
    background: var(--surface-alt, #f9fafb);
    border: 1px solid var(--line, #e5e7eb);
    border-radius: 10px;
    padding: 0.9rem 1.05rem;
    font-size: 0.87rem;
    line-height: 1.5;
  }
  .gr-rcpt-kicker {
    font-size: 0.72rem;
    font-weight: 700;
    letter-spacing: 0.06em;
    text-transform: uppercase;
    color: var(--muted, #6b7280);
    margin-bottom: 0.4rem;
  }
  .gr-rcpt-table-wrap {
    overflow-x: auto;
    border: 1px solid var(--line, #e5e7eb);
    border-radius: 10px;
    margin-bottom: 1.35rem;
  }
  .gr-rcpt-table {
    width: 100%;
    border-collapse: collapse;
    font-size: 0.89rem;
    margin: 0;
  }
  .gr-rcpt-table thead th {
    padding: 0.65rem 0.8rem;
    font-size: 0.72rem;
    font-weight: 700;
    letter-spacing: 0.04em;
    text-transform: uppercase;
    color: var(--muted, #6b7280);
    background: var(--surface-alt, #f9fafb);
    border-bottom: 1px solid var(--line, #e5e7eb);
    text-align: left;
  }
  .gr-rcpt-table tbody td {
    padding: 0.75rem 0.8rem;
    border-bottom: 1px solid var(--line, #f1f5f9);
    vertical-align: top;
  }
  .gr-rcpt-table tbody tr:last-child td {
    border-bottom: none;
  }
  .gr-rcpt-bottom-grid {
    display: grid;
    grid-template-columns: minmax(0, 0.95fr) minmax(0, 1.05fr);
    gap: 1.15rem;
    align-items: start;
  }
  .gr-rcpt-pay-box,
  .gr-rcpt-totals-box {
    border: 1px solid var(--line, #e5e7eb);
    border-radius: 10px;
    padding: 0.95rem 1.1rem;
    font-size: 0.88rem;
  }
  .gr-rcpt-pay-box {
    background: var(--surface-alt, #f9fafb);
  }
  .gr-rcpt-row {
    display: flex;
    justify-content: space-between;
    align-items: baseline;
    gap: 0.75rem;
    padding: 0.24rem 0;
  }
  .gr-rcpt-grand {
    margin-top: 0.35rem;
    padding-top: 0.55rem;
    border-top: 1.5px solid var(--line-strong, #d1d5db);
    font-size: 1.12rem;
    font-weight: 800;
  }
  .gr-rcpt-foot-note {
    margin-top: 1.5rem;
    padding-top: 0.9rem;
    border-top: 1px dashed var(--line-strong, #d1d5db);
    display: flex;
    justify-content: space-between;
    align-items: center;
    flex-wrap: wrap;
    gap: 0.65rem;
    font-size: 0.8rem;
  }

  #grooming-receipt-print-portal {
    display: none;
  }

  @media (max-width: 680px) {
    dialog#grooming-receipt-modal.gr-rcpt-dialog {
      width: 96vw;
      max-height: 92vh;
    }
    .gr-rcpt-shell { max-height: 92vh; }
    .gr-rcpt-modal-head,
    .gr-rcpt-modal-body,
    .gr-rcpt-modal-foot {
      padding-left: 1rem;
      padding-right: 1rem;
    }
    .gr-rcpt-doc-meta { text-align: left; }
    .gr-rcpt-meta-grid,
    .gr-rcpt-bottom-grid {
      grid-template-columns: 1fr;
    }
  }

  @media print {
    @page { margin: 12mm; }
    body.is-printing-receipt-portal > *:not(#grooming-receipt-print-portal) {
      display: none !important;
    }
    body.is-printing-receipt-portal #grooming-receipt-print-portal {
      display: block !important;
      background: #ffffff !important;
      color: #111827 !important;
      padding: 0 !important;
      margin: 0 !important;
      -webkit-print-color-adjust: exact;
      print-color-adjust: exact;
    }
    body.is-printing-receipt-portal #grooming-receipt-print-portal .gr-rcpt-sheet {
      border: 1px solid #d1d5db;
      border-radius: 8px;
      padding: 1.4rem 1.6rem;
    }
    body.is-printing-receipt-portal .gr-rcpt-meta-box,
    body.is-printing-receipt-portal .gr-rcpt-pay-box,
    body.is-printing-receipt-portal .gr-rcpt-totals-box,
    body.is-printing-receipt-portal .gr-rcpt-table tr {
      break-inside: avoid;
      page-break-inside: avoid;
    }
  }
</style>

<dialog id="grooming-receipt-modal" class="modal gr-rcpt-dialog" aria-labelledby="gr-rcpt-modal-title">
  <div class="gr-rcpt-shell">
    <div class="gr-rcpt-modal-head">
      <div style="display: flex; align-items: center; gap: 0.6rem; flex-wrap: wrap;">
        <h2 id="gr-rcpt-modal-title" style="margin: 0; font-size: 1.15rem;">Receipt</h2>
        <span id="gr-rcpt-modal-num" class="caption muted tabular" style="font-weight: 700;"></span>
      </div>
      <button type="button" class="gr-rcpt-close-btn" onclick="closeGroomingReceiptModal()" aria-label="Close receipt">&times;</button>
    </div>

    <div class="gr-rcpt-modal-body">
      <div id="grooming-receipt-modal-content">
        <p class="muted" style="text-align: center; padding: 2rem 0;">Loading receipt...</p>
      </div>
    </div>

    <div class="gr-rcpt-modal-foot">
      <button type="button" class="btn primary btn-sm" id="gr-rcpt-print-btn" onclick="printGroomingReceiptModal()">
        Print / Save PDF
      </button>
    </div>
  </div>
</dialog>

<script>
(function() {
  function esc(str) {
    return String(str == null ? '' : str)
      .replace(/&/g, '&amp;')
      .replace(/</g, '&lt;')
      .replace(/>/g, '&gt;')
      .replace(/"/g, '&quot;');
  }

  function fmtMoney(v) {
    var n = parseFloat(v || 0);
    if (isNaN(n)) n = 0;
    return '₱' + n.toFixed(2);
  }

  function renderReceiptSheetHtml(rcpt) {
    var biz = rcpt.business || {};
    var cust = rcpt.customer || {};
    var contactLine = [biz.phone, biz.email].filter(Boolean).join(' · ');
    var items = Array.isArray(rcpt.items) ? rcpt.items : [];
    var rowsHtml = '';

    items.forEach(function(it) {
      var origUnit = parseFloat(it.original_unit_price != null ? it.original_unit_price : (it.unit_price || 0));
      var discAmt = parseFloat(it.discount_amount || 0);
      var netSub = parseFloat(it.net_subtotal != null ? it.net_subtotal : (it.subtotal || 0));
      var isWaived = !!it.waived || (netSub <= 0 && origUnit > 0);
      var discCell = '<span class="muted">—</span>';
      if (isWaived) {
        discCell = '<span class="status ok">Waived (₱0.00)</span>' +
                   (discAmt > 0 ? '<div class="caption muted" style="margin-top:0.15rem;">-' + fmtMoney(discAmt) + '</div>' : '');
      } else if (discAmt > 0) {
        var pctText = (it.discount_mode === 'percent' && it.discount_value)
          ? ' (' + parseFloat(it.discount_value).toString().replace(/\.0+$/, '') + '%)'
          : '';
        discCell = '<span style="color:#059669; font-weight:600;">-' + fmtMoney(discAmt) + pctText + '</span>';
      }
      var reasonHtml = it.reason ? '<div class="caption muted" style="margin-top:0.2rem;">Note: ' + esc(it.reason) + '</div>' : '';
      var pkgHtml = it.is_package ? ' <span class="meta-label">Package</span>' : '';

      rowsHtml += '<tr>' +
                    '<td><div style="font-weight:700;">' + esc(it.service_name || 'Grooming Service') + pkgHtml + '</div>' + reasonHtml + '</td>' +
                    '<td class="tabular" style="text-align:center;">' + Math.max(1, parseInt(it.quantity || 1, 10)) + '</td>' +
                    '<td class="tabular" style="text-align:right;">' + fmtMoney(origUnit) + '</td>' +
                    '<td class="tabular" style="text-align:right;">' + discCell + '</td>' +
                    '<td class="tabular" style="text-align:right; font-weight:700;">' + fmtMoney(netSub) + '</td>' +
                  '</tr>';
    });

    var discountSummaryRow = parseFloat(rcpt.discount_total || 0) > 0
      ? '<div class="gr-rcpt-row" style="color:#059669; font-weight:600;"><span>Total Discounts / Waivers</span><span class="tabular">-' + fmtMoney(rcpt.discount_total) + '</span></div>'
      : '';

    var paidRows = rcpt.is_paid
      ? '<div class="gr-rcpt-row"><span class="muted">Amount Received</span><span class="tabular" style="font-weight:600;">' + fmtMoney(rcpt.payment_received) + '</span></div>' +
        '<div class="gr-rcpt-row"><span class="muted">Change Given</span><span class="tabular" style="font-weight:600;">' + fmtMoney(rcpt.change_given) + '</span></div>'
      : '';

    var custTag = cust.id_display
      ? ' <span class="caption muted">(#' + parseInt(cust.id_display, 10) + ')</span>'
      : ' <span class="meta-label">Guest</span>';

    return '<article class="gr-rcpt-sheet" id="grooming-receipt-modal-sheet">' +
             '<header class="gr-rcpt-sheet-head">' +
               '<div class="gr-rcpt-brand">' +
                 '<img src="/assets/images/branding/pawcarino-emblem.svg" alt="PawCariño" class="gr-rcpt-emblem" width="42" height="42">' +
                 '<div>' +
                   '<p class="eyebrow" style="margin:0 0 0.15rem 0;">Grooming Services</p>' +
                   '<h3 style="margin:0; font-size:1.3rem; line-height:1.2;">' + esc(biz.name || 'PawCariño Grooming Services') + '</h3>' +
                   (contactLine ? '<p class="caption muted" style="margin:0.25rem 0 0 0;">' + esc(contactLine) + '</p>' : '') +
                 '</div>' +
               '</div>' +
               '<div class="gr-rcpt-doc-meta">' +
                 '<div class="caption muted" style="font-weight:800; letter-spacing:0.06em; text-transform:uppercase;">' + esc(rcpt.doc_title || 'Official Service Receipt') + '</div>' +
                 '<div class="tabular" style="font-size:1.15rem; font-weight:800; color:var(--brand, #0e8a75); margin-top:0.15rem;">' + esc(rcpt.doc_number || '') + '</div>' +
                 '<div class="caption muted" style="margin-top:0.15rem;">Issued: ' + esc(rcpt.issued_display || '') + '</div>' +
                 '<div style="margin-top:0.4rem;"><span class="status ' + (rcpt.is_paid ? 'ok' : 'warn') + '">' + (rcpt.is_paid ? 'PAID' : 'UNPAID INVOICE') + '</span></div>' +
               '</div>' +
             '</header>' +
             '<section class="gr-rcpt-meta-grid">' +
               '<div class="gr-rcpt-meta-box">' +
                 '<div class="gr-rcpt-kicker">Billed To</div>' +
                 '<div style="font-weight:700;">' + esc(cust.name || 'Customer') + custTag + '</div>' +
                 (cust.phone ? '<div class="caption muted">Phone: ' + esc(cust.phone) + '</div>' : '') +
                 (cust.email ? '<div class="caption muted">Email: ' + esc(cust.email) + '</div>' : '') +
                 '<div style="margin-top:0.4rem;"><strong>Pet(s):</strong> ' + esc(rcpt.pets_summary || '—') + '</div>' +
               '</div>' +
               '<div class="gr-rcpt-meta-box">' +
                 '<div class="gr-rcpt-kicker">Session Details</div>' +
                 '<div><strong>Appointment:</strong> <span class="tabular">#' + parseInt(rcpt.appointment_id || 0, 10) + '</span></div>' +
                 '<div><strong>Schedule:</strong> ' + esc(rcpt.formatted_date || '') + (rcpt.time_coverage ? ' (' + esc(rcpt.time_coverage) + ')' : '') + '</div>' +
                 '<div><strong>Processed By:</strong> ' + esc(rcpt.billed_by_name || 'Grooming Receptionist') + '</div>' +
               '</div>' +
             '</section>' +
             '<section class="gr-rcpt-table-wrap">' +
               '<table class="gr-rcpt-table">' +
                 '<thead><tr>' +
                   '<th>Service</th>' +
                   '<th style="text-align:center;">Qty</th>' +
                   '<th style="text-align:right;">Unit Price</th>' +
                   '<th style="text-align:right;">Discount / Adjustment</th>' +
                   '<th style="text-align:right;">Amount</th>' +
                 '</tr></thead>' +
                 '<tbody>' + rowsHtml + '</tbody>' +
               '</table>' +
             '</section>' +
             '<section class="gr-rcpt-bottom-grid">' +
               '<div class="gr-rcpt-pay-box">' +
                 '<div class="gr-rcpt-kicker">Payment Information</div>' +
                 '<div class="gr-rcpt-row"><span class="muted">Status</span><span style="font-weight:700;">' + (rcpt.is_paid ? 'Settled / Paid' : 'Awaiting Payment') + '</span></div>' +
                 '<div class="gr-rcpt-row"><span class="muted">Method</span><span style="font-weight:600;">' + esc(rcpt.payment_method_label || 'Cash') + '</span></div>' +
                 paidRows +
               '</div>' +
               '<div class="gr-rcpt-totals-box">' +
                 '<div class="gr-rcpt-kicker">Summary</div>' +
                 '<div class="gr-rcpt-row"><span class="muted">Original Subtotal</span><span class="tabular">' + fmtMoney(rcpt.original_total) + '</span></div>' +
                 discountSummaryRow +
                 '<div class="gr-rcpt-row gr-rcpt-grand"><span>' + (rcpt.is_paid ? 'Total Paid' : 'Total Amount Due') + '</span><span class="tabular" style="color:var(--brand, #0e8a75);">' + fmtMoney(rcpt.final_total) + '</span></div>' +
               '</div>' +
             '</section>' +
             '<footer class="gr-rcpt-foot-note muted">' +
               '<span>Thank you for trusting ' + esc(biz.name || 'PawCariño Grooming Services') + ' with your pet\'s care.</span>' +
               '<span class="tabular">Ref: ' + esc(rcpt.doc_number || '') + ' · Appt #' + parseInt(rcpt.appointment_id || 0, 10) + '</span>' +
             '</footer>' +
           '</article>';
  }

  window.openGroomingReceiptModal = function(apptId) {
    var dlg = document.getElementById('grooming-receipt-modal');
    var content = document.getElementById('grooming-receipt-modal-content');
    var numEl = document.getElementById('gr-rcpt-modal-num');
    var titleEl = document.getElementById('gr-rcpt-modal-title');
    if (!dlg || !content) return;

    if (numEl) numEl.textContent = '';
    if (titleEl) titleEl.textContent = 'Receipt';
    content.innerHTML = '<p class="muted" style="text-align:center; padding:2rem 0;">Loading receipt...</p>';

    if (typeof dlg.showModal === 'function') {
      if (!dlg.open) dlg.showModal();
    } else {
      dlg.setAttribute('open', '');
    }
    document.body.classList.add('has-modal-open');

    fetch('/grooming/receptionist/billing/appointments/' + parseInt(apptId, 10) + '/receipt?format=json', {
      headers: { 'Accept': 'application/json' }
    })
      .then(function(res) { return res.json(); })
      .then(function(data) {
        if (!data.ok || !data.receipt) {
          content.innerHTML = '<p style="color:var(--err, #dc2626); text-align:center; padding:1.5rem 0;">' + esc(data.error || 'Unable to load receipt.') + '</p>';
          return;
        }
        var rcpt = data.receipt;
        if (titleEl) titleEl.textContent = rcpt.is_paid ? 'Official Receipt' : 'Service Invoice';
        if (numEl) numEl.textContent = rcpt.doc_number || '';
        content.innerHTML = renderReceiptSheetHtml(rcpt);
        var bodyEl = dlg.querySelector('.gr-rcpt-modal-body');
        if (bodyEl) bodyEl.scrollTop = 0;
      })
      .catch(function() {
        content.innerHTML = '<p style="color:var(--err, #dc2626); text-align:center; padding:1.5rem 0;">Failed to load receipt. Please try again.</p>';
      });
  };

  window.closeGroomingReceiptModal = function() {
    var dlg = document.getElementById('grooming-receipt-modal');
    if (!dlg) return;
    if (typeof dlg.close === 'function') {
      if (dlg.open) dlg.close();
    } else {
      dlg.removeAttribute('open');
    }
    document.body.classList.remove('has-modal-open');
  };

  window.printGroomingReceiptModal = function() {
    var sheet = document.getElementById('grooming-receipt-modal-sheet');
    if (!sheet) return;
    var portal = document.getElementById('grooming-receipt-print-portal');
    if (!portal) {
      portal = document.createElement('div');
      portal.id = 'grooming-receipt-print-portal';
      document.body.appendChild(portal);
    }
    portal.innerHTML = sheet.outerHTML;
    document.body.classList.add('is-printing-receipt-portal');
    var cleanup = function() {
      document.body.classList.remove('is-printing-receipt-portal');
      portal.innerHTML = '';
      window.removeEventListener('afterprint', cleanup);
    };
    window.addEventListener('afterprint', cleanup);
    window.print();
    setTimeout(cleanup, 1500);
  };

  document.addEventListener('DOMContentLoaded', function() {
    var dlg = document.getElementById('grooming-receipt-modal');
    if (!dlg) return;
    dlg.addEventListener('cancel', function() {
      document.body.classList.remove('has-modal-open');
    });
    var downOnBackdrop = false;
    dlg.addEventListener('mousedown', function(e) {
      downOnBackdrop = (e.target === dlg);
    });
    dlg.addEventListener('click', function(e) {
      if (e.target === dlg && downOnBackdrop) {
        window.closeGroomingReceiptModal();
      }
      downOnBackdrop = false;
    });
  });
})();
</script>
