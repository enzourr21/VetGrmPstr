<?php
$rec = $record ?? [];
$isPaid = !empty($isPaid);
$apptId = (int)($rec['appointment_id'] ?? 0);
$invId = $invoiceId ?? null;
$docNumber = $invId ? ('#INV-' . (int)$invId) : ('#DRAFT-' . $apptId);
$docTitle = $isPaid ? 'Official Service Receipt' : 'Service Invoice';
$items = is_array($items ?? null) ? $items : [];
$originalTotal = (float)($originalTotal ?? 0);
$discountTotal = (float)($discountTotal ?? 0);
$finalTotal = (float)($finalTotal ?? 0);
$paymentMethod = strtolower(trim((string)($paymentMethod ?? '')));
$paymentMethodLabel = match ($paymentMethod) {
    'cash' => 'Cash',
    'gcash' => 'GCash',
    'maya' => 'Maya',
    'other' => 'Other / Card',
    'waived', 'complimentary' => 'Waived / Complimentary (₱0.00)',
    default => $isPaid ? ($finalTotal <= 0.0 ? 'Waived / Complimentary (₱0.00)' : 'Cash') : 'Pending Payment',
};
$paymentReceived = (float)($paymentReceived ?? 0);
$changeGiven = (float)($changeGiven ?? 0);
$biz = is_array($businessSettings ?? null) ? $businessSettings : [];
$bizName = trim((string)($biz['business_name'] ?? ''));
if ($bizName === '') {
    $bizName = \App\Services\Payment\UnitPaymentConfigService::defaultBusinessName('Grooming Services');
}
$bizEmail = trim((string)($biz['business_email'] ?? ''));
$bizPhone = trim((string)($biz['contact_number'] ?? ''));
$issuedDisplay = !empty($invoiceDate) ? date('F j, Y · g:i A', strtotime((string)$invoiceDate)) : date('F j, Y · g:i A');
?>

<style>
  .receipt-shell {
    max-width: 820px;
    margin: 0 auto 2.5rem auto;
  }
  .receipt-toolbar {
    display: flex;
    justify-content: space-between;
    align-items: center;
    flex-wrap: wrap;
    gap: 0.75rem;
    margin-bottom: 1.25rem;
  }
  .receipt-sheet {
    padding: 2.25rem 2.4rem;
    border-radius: 16px;
    background: var(--surface, #ffffff);
    border: 1px solid var(--line, #e5e7eb);
  }
  .receipt-header {
    display: flex;
    justify-content: space-between;
    align-items: flex-start;
    gap: 1.5rem;
    flex-wrap: wrap;
    padding-bottom: 1.4rem;
    border-bottom: 2px solid var(--line, #e5e7eb);
    margin-bottom: 1.5rem;
  }
  .receipt-brand-block {
    display: flex;
    align-items: flex-start;
    gap: 0.9rem;
  }
  .receipt-brand-emblem {
    width: 44px;
    height: 44px;
    flex-shrink: 0;
    border-radius: 10px;
    object-fit: contain;
    margin-top: 0.1rem;
  }
  .receipt-doc-block {
    text-align: right;
  }
  .receipt-doc-type {
    font-size: 0.74rem;
    font-weight: 800;
    letter-spacing: 0.08em;
    text-transform: uppercase;
    color: var(--muted, #6b7280);
  }
  .receipt-doc-num {
    font-size: 1.3rem;
    font-weight: 800;
    color: var(--brand, #0e8a75);
    margin-top: 0.15rem;
  }
  .receipt-meta-grid {
    display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr));
    gap: 1rem;
    margin-bottom: 1.6rem;
  }
  .receipt-meta-box {
    background: var(--surface-alt, #f9fafb);
    border: 1px solid var(--line, #e5e7eb);
    border-radius: 12px;
    padding: 1rem 1.15rem;
    font-size: 0.88rem;
    line-height: 1.55;
  }
  .receipt-meta-kicker {
    font-size: 0.72rem;
    font-weight: 700;
    letter-spacing: 0.06em;
    text-transform: uppercase;
    color: var(--muted, #6b7280);
    margin-bottom: 0.45rem;
  }
  .receipt-items-wrap {
    border: 1px solid var(--line, #e5e7eb);
    border-radius: 12px;
    overflow-x: auto;
    margin-bottom: 1.5rem;
  }
  .receipt-items-table {
    width: 100%;
    border-collapse: collapse;
    font-size: 0.9rem;
    margin: 0;
  }
  .receipt-items-table thead th {
    padding: 0.75rem 0.9rem;
    font-size: 0.74rem;
    font-weight: 700;
    letter-spacing: 0.04em;
    text-transform: uppercase;
    color: var(--muted, #6b7280);
    background: var(--surface-alt, #f9fafb);
    border-bottom: 1px solid var(--line, #e5e7eb);
    text-align: left;
  }
  .receipt-items-table tbody td {
    padding: 0.85rem 0.9rem;
    border-bottom: 1px solid var(--line, #f1f5f9);
    vertical-align: top;
  }
  .receipt-items-table tbody tr:last-child td {
    border-bottom: none;
  }
  .receipt-bottom-grid {
    display: grid;
    grid-template-columns: minmax(0, 0.95fr) minmax(0, 1.05fr);
    gap: 1.25rem;
    align-items: start;
  }
  .receipt-payment-box {
    background: var(--surface-alt, #f9fafb);
    border: 1px solid var(--line, #e5e7eb);
    border-radius: 12px;
    padding: 1rem 1.15rem;
    font-size: 0.88rem;
  }
  .receipt-payment-row {
    display: flex;
    justify-content: space-between;
    align-items: baseline;
    gap: 0.75rem;
    padding: 0.28rem 0;
  }
  .receipt-totals-box {
    border: 1px solid var(--line, #e5e7eb);
    border-radius: 12px;
    padding: 1rem 1.2rem;
    display: flex;
    flex-direction: column;
    gap: 0.5rem;
    font-size: 0.92rem;
    background: var(--surface, #ffffff);
  }
  .receipt-totals-row {
    display: flex;
    justify-content: space-between;
    align-items: baseline;
    gap: 1rem;
  }
  .receipt-totals-grand {
    padding-top: 0.65rem;
    margin-top: 0.25rem;
    border-top: 1.5px solid var(--line-strong, #d1d5db);
    font-size: 1.18rem;
    font-weight: 800;
  }
  .receipt-footer-note {
    margin-top: 1.85rem;
    padding-top: 1rem;
    border-top: 1px dashed var(--line-strong, #d1d5db);
    display: flex;
    justify-content: space-between;
    align-items: center;
    flex-wrap: wrap;
    gap: 0.75rem;
    font-size: 0.82rem;
  }

  @media (max-width: 680px) {
    .receipt-sheet {
      padding: 1.35rem 1.1rem;
    }
    .receipt-doc-block {
      text-align: left;
    }
    .receipt-meta-grid,
    .receipt-bottom-grid {
      grid-template-columns: 1fr;
    }
  }

  @media print {
    @page {
      margin: 12mm;
    }
    .topbar,
    .scenic-rail,
    .foot,
    .flash,
    .no-print,
    .ui-toast-region,
    a.skip {
      display: none !important;
    }
    html,
    body,
    main#main {
      background: #ffffff !important;
      color: #111827 !important;
      margin: 0 !important;
      padding: 0 !important;
      max-width: none !important;
      width: 100% !important;
      -webkit-print-color-adjust: exact;
      print-color-adjust: exact;
    }
    .receipt-shell {
      max-width: 100% !important;
      margin: 0 !important;
    }
    .receipt-sheet {
      box-shadow: none !important;
      border: 1px solid #d1d5db !important;
      border-radius: 8px !important;
      padding: 1.4rem 1.6rem !important;
    }
    .receipt-meta-box,
    .receipt-payment-box,
    .receipt-totals-box,
    .receipt-items-table tr {
      break-inside: avoid;
      page-break-inside: avoid;
    }
  }
</style>

<div class="receipt-shell">
  <div class="receipt-toolbar no-print">
    <div style="display: flex; gap: 0.5rem; flex-wrap: wrap;">
      <a href="/grooming/receptionist/billing" class="btn ghost btn-sm">&larr; Back to Billing</a>
      <a href="/grooming/receptionist/records" class="btn ghost btn-sm">Records</a>
    </div>
    <div style="display: flex; gap: 0.5rem; flex-wrap: wrap;">
      <?php if (!$isPaid): ?>
        <a href="/grooming/receptionist/billing?bill=<?= $apptId ?>" class="btn secondary btn-sm">Settle &amp; Apply Discounts</a>
      <?php endif; ?>
      <button type="button" class="btn primary btn-sm" id="print-receipt-btn" onclick="window.print()">
        Print / Save PDF
      </button>
    </div>
  </div>

  <article class="card receipt-sheet" id="grooming-receipt-document" data-invoice-status="<?= $isPaid ? 'paid' : 'unpaid' ?>">
    <header class="receipt-header">
      <div class="receipt-brand-block">
        <img
          src="/assets/images/branding/pawcarino-emblem.svg"
          alt="PawCariño"
          class="receipt-brand-emblem"
          width="44"
          height="44"
        >
        <div>
          <p class="eyebrow" style="margin: 0 0 0.2rem 0;">Grooming Services</p>
          <h1 style="margin: 0; font-size: 1.45rem; line-height: 1.2;"><?= e($bizName) ?></h1>
          <?php if ($bizPhone !== '' || $bizEmail !== ''): ?>
            <p class="caption muted" style="margin: 0.3rem 0 0 0;">
              <?= e(implode(' · ', array_filter([$bizPhone, $bizEmail]))) ?>
            </p>
          <?php endif; ?>
        </div>
      </div>

      <div class="receipt-doc-block">
        <div class="receipt-doc-type"><?= e($docTitle) ?></div>
        <div class="receipt-doc-num tabular"><?= e($docNumber) ?></div>
        <div class="caption muted" style="margin-top: 0.2rem;">Issued: <?= e($issuedDisplay) ?></div>
        <div style="margin-top: 0.5rem;">
          <span class="status <?= $isPaid ? 'ok' : 'warn' ?>"><?= $isPaid ? 'PAID' : 'UNPAID INVOICE' ?></span>
        </div>
      </div>
    </header>

    <section class="receipt-meta-grid" aria-label="Customer and Session Details">
      <div class="receipt-meta-box">
        <div class="receipt-meta-kicker">Billed To</div>
        <div style="font-weight: 700; font-size: 0.98rem;">
          <?= e((string)($rec['customer_display_name'] ?? 'Customer')) ?>
          <?php if (!empty($rec['customer_id_display'])): ?>
            <span class="caption muted">(#<?= (int)$rec['customer_id_display'] ?>)</span>
          <?php else: ?>
            <span class="meta-label">Guest</span>
          <?php endif; ?>
        </div>
        <?php if (!empty($rec['customer_phone'])): ?>
          <div class="caption muted">Phone: <?= e((string)$rec['customer_phone']) ?></div>
        <?php endif; ?>
        <?php if (!empty($rec['email'])): ?>
          <div class="caption muted">Email: <?= e((string)$rec['email']) ?></div>
        <?php endif; ?>
        <div style="margin-top: 0.45rem;"><strong>Pet(s):</strong> <?= e((string)($rec['pets_summary'] ?? '—')) ?></div>
      </div>

      <div class="receipt-meta-box">
        <div class="receipt-meta-kicker">Session Details</div>
        <div><strong>Appointment:</strong> <span class="tabular">#<?= $apptId ?></span></div>
        <div><strong>Schedule:</strong> <?= e((string)($rec['formatted_date'] ?? '')) ?> (<?= e((string)($rec['time_coverage'] ?? '')) ?>)</div>
        <?php if (!empty($rec['assigned_employee_display']) && $rec['assigned_employee_display'] !== 'No participants yet'): ?>
          <div><strong>Grooming Staff:</strong> <?= e((string)$rec['assigned_employee_display']) ?></div>
        <?php endif; ?>
        <div><strong>Processed By:</strong> <?= e((string)($billedByName ?? 'Grooming Receptionist')) ?></div>
      </div>
    </section>

    <section class="receipt-items-wrap" aria-label="Itemized Services">
      <table class="receipt-items-table">
        <thead>
          <tr>
            <th>Service</th>
            <th style="text-align: center;">Qty</th>
            <th style="text-align: right;">Unit Price</th>
            <th style="text-align: right;">Discount / Adjustment</th>
            <th style="text-align: right;">Amount</th>
          </tr>
        </thead>
        <tbody>
          <?php foreach ($items as $it): ?>
            <?php
              $origUnit = (float)($it['original_unit_price'] ?? $it['unit_price'] ?? 0);
              $discAmt = (float)($it['discount_amount'] ?? 0);
              $netSub = (float)($it['net_subtotal'] ?? $it['subtotal'] ?? 0);
              $isWaived = !empty($it['waived']) || ($netSub <= 0.0 && $origUnit > 0.0);
              $discMode = (string)($it['discount_mode'] ?? 'none');
              $discVal = (float)($it['discount_value'] ?? 0);
              $reason = trim((string)($it['reason'] ?? ''));
            ?>
            <tr>
              <td>
                <div style="font-weight: 700;">
                  <?= e((string)($it['service_name'] ?? 'Grooming Service')) ?>
                  <?php if (!empty($it['is_package'])): ?>
                    <span class="meta-label">Package</span>
                  <?php endif; ?>
                </div>
                <?php if ($reason !== ''): ?>
                  <div class="caption muted" style="margin-top: 0.2rem;">Note: <?= e($reason) ?></div>
                <?php endif; ?>
              </td>
              <td class="tabular" style="text-align: center;"><?= max(1, (int)($it['quantity'] ?? 1)) ?></td>
              <td class="tabular" style="text-align: right;">₱<?= number_format($origUnit, 2) ?></td>
              <td class="tabular" style="text-align: right;">
                <?php if ($isWaived): ?>
                  <span class="status ok">Waived (₱0.00)</span>
                  <?php if ($discAmt > 0): ?>
                    <div class="caption muted" style="margin-top: 0.15rem;">-₱<?= number_format($discAmt, 2) ?></div>
                  <?php endif; ?>
                <?php elseif ($discAmt > 0): ?>
                  <span style="color: #059669; font-weight: 600;">
                    -₱<?= number_format($discAmt, 2) ?>
                    <?php if ($discMode === 'percent'): ?>
                      (<?= rtrim(rtrim(number_format($discVal, 2), '0'), '.') ?>%)
                    <?php endif; ?>
                  </span>
                <?php else: ?>
                  <span class="muted">—</span>
                <?php endif; ?>
              </td>
              <td class="tabular" style="text-align: right; font-weight: 700;">
                ₱<?= number_format($netSub, 2) ?>
              </td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </section>

    <section class="receipt-bottom-grid" aria-label="Payment and Totals">
      <div class="receipt-payment-box">
        <div class="receipt-meta-kicker">Payment Information</div>
        <div class="receipt-payment-row">
          <span class="muted">Status</span>
          <span style="font-weight: 700;"><?= $isPaid ? 'Settled / Paid' : 'Awaiting Payment' ?></span>
        </div>
        <div class="receipt-payment-row">
          <span class="muted">Method</span>
          <span style="font-weight: 600;"><?= e($paymentMethodLabel) ?></span>
        </div>
        <?php if ($isPaid): ?>
          <div class="receipt-payment-row">
            <span class="muted">Amount Received</span>
            <span class="tabular" style="font-weight: 600;">₱<?= number_format($paymentReceived, 2) ?></span>
          </div>
          <div class="receipt-payment-row">
            <span class="muted">Change Given</span>
            <span class="tabular" style="font-weight: 600;">₱<?= number_format($changeGiven, 2) ?></span>
          </div>
        <?php endif; ?>
      </div>

      <div class="receipt-totals-box">
        <div class="receipt-meta-kicker" style="margin-bottom: 0.15rem;">Summary</div>
        <div class="receipt-totals-row">
          <span class="muted">Original Subtotal</span>
          <span class="tabular">₱<?= number_format($originalTotal, 2) ?></span>
        </div>
        <?php if ($discountTotal > 0.0): ?>
          <div class="receipt-totals-row" style="color: #059669; font-weight: 600;">
            <span>Total Discounts / Waivers</span>
            <span class="tabular">-₱<?= number_format($discountTotal, 2) ?></span>
          </div>
        <?php endif; ?>
        <div class="receipt-totals-row receipt-totals-grand">
          <span><?= $isPaid ? 'Total Paid' : 'Total Amount Due' ?></span>
          <span class="tabular" style="color: var(--brand, #0e8a75);">₱<?= number_format($finalTotal, 2) ?></span>
        </div>
      </div>
    </section>

    <footer class="receipt-footer-note muted">
      <span>Thank you for trusting <?= e($bizName) ?> with your pet's care.</span>
      <span class="tabular">Ref: <?= e($docNumber) ?> · Appt #<?= $apptId ?></span>
    </footer>
  </article>
</div>
