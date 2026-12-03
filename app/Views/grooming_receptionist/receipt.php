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
$bizName = trim((string)($biz['business_name'] ?? 'PawCariño Grooming Services'));
$bizEmail = trim((string)($biz['business_email'] ?? ''));
$bizPhone = trim((string)($biz['contact_number'] ?? ''));
$issuedDisplay = !empty($invoiceDate) ? date('F j, Y · g:i A', strtotime((string)$invoiceDate)) : date('F j, Y · g:i A');
?>

<style>
  .receipt-shell {
    max-width: 780px;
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
    padding: 2rem;
    border-radius: 14px;
  }
  .receipt-header {
    display: flex;
    justify-content: space-between;
    align-items: flex-start;
    gap: 1.25rem;
    flex-wrap: wrap;
    padding-bottom: 1.25rem;
    border-bottom: 1.5px solid var(--border, #e5e7eb);
    margin-bottom: 1.35rem;
  }
  .receipt-meta-grid {
    display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr));
    gap: 1rem;
    margin-bottom: 1.4rem;
  }
  .receipt-meta-box {
    background: var(--surface-alt, #f9fafb);
    border: 1px solid var(--border, #e5e7eb);
    border-radius: 10px;
    padding: 0.95rem 1.1rem;
    font-size: 0.88rem;
  }
  .receipt-totals {
    margin-left: auto;
    max-width: 340px;
    margin-top: 1.15rem;
    display: flex;
    flex-direction: column;
    gap: 0.45rem;
    font-size: 0.92rem;
  }
  .receipt-totals-row {
    display: flex;
    justify-content: space-between;
    align-items: baseline;
    gap: 1rem;
  }
  .receipt-totals-grand {
    padding-top: 0.6rem;
    margin-top: 0.25rem;
    border-top: 1.5px solid var(--border, #d1d5db);
    font-size: 1.15rem;
    font-weight: 800;
  }
  .receipt-footer-note {
    margin-top: 1.75rem;
    padding-top: 1rem;
    border-top: 1px dashed var(--border, #d1d5db);
    display: flex;
    justify-content: space-between;
    align-items: center;
    flex-wrap: wrap;
    gap: 0.75rem;
    font-size: 0.82rem;
  }
  @media (max-width: 640px) {
    .receipt-meta-grid { grid-template-columns: 1fr; }
    .receipt-sheet { padding: 1.25rem; }
  }
  @media print {
    .topbar, .scenic-rail, .foot, .flash, .no-print, .ui-toast-region {
      display: none !important;
    }
    body, main#main {
      background: #fff !important;
      margin: 0 !important;
      padding: 0 !important;
      max-width: none !important;
    }
    .receipt-shell {
      max-width: 100% !important;
      margin: 0 !important;
    }
    .receipt-sheet {
      box-shadow: none !important;
      border: 1px solid #d1d5db !important;
      padding: 1.25rem !important;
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
      <div>
        <p class="eyebrow" style="margin: 0 0 0.25rem 0;">PawCariño · Grooming Services</p>
        <h1 style="margin: 0; font-size: 1.55rem;"><?= e($bizName) ?></h1>
        <?php if ($bizPhone !== '' || $bizEmail !== ''): ?>
          <p class="caption muted" style="margin: 0.3rem 0 0 0;">
            <?= e(implode(' · ', array_filter([$bizPhone, $bizEmail]))) ?>
          </p>
        <?php endif; ?>
      </div>
      <div style="text-align: right;">
        <div style="font-size: 1.15rem; font-weight: 800; letter-spacing: -0.01em;"><?= e($docTitle) ?></div>
        <div class="tabular" style="font-weight: 700; color: var(--brand, #0e8a75); margin-top: 0.2rem;"><?= e($docNumber) ?></div>
        <div class="caption muted" style="margin-top: 0.2rem;">Issued: <?= e($issuedDisplay) ?></div>
        <div style="margin-top: 0.45rem;">
          <span class="status <?= $isPaid ? 'ok' : 'warn' ?>"><?= $isPaid ? 'PAID' : 'UNPAID INVOICE' ?></span>
        </div>
      </div>
    </header>

    <section class="receipt-meta-grid">
      <div class="receipt-meta-box">
        <div class="caption muted" style="text-transform: uppercase; font-weight: 700; margin-bottom: 0.45rem;">Billed To</div>
        <div style="font-weight: 700; font-size: 0.98rem;">
          <?= e((string)($rec['customer_display_name'] ?? 'Customer')) ?>
          <?php if (!empty($rec['customer_id_display'])): ?>
            <span class="caption muted">(#<?= (int)$rec['customer_id_display'] ?>)</span>
          <?php else: ?>
            <span class="meta-label">Guest</span>
          <?php endif; ?>
        </div>
        <?php if (!empty($rec['customer_phone'])): ?>
          <div class="caption muted" style="margin-top: 0.2rem;">Phone: <?= e((string)$rec['customer_phone']) ?></div>
        <?php endif; ?>
        <?php if (!empty($rec['email'])): ?>
          <div class="caption muted" style="margin-top: 0.1rem;">Email: <?= e((string)$rec['email']) ?></div>
        <?php endif; ?>
        <div style="margin-top: 0.45rem;"><strong>Pet(s):</strong> <?= e((string)($rec['pets_summary'] ?? '—')) ?></div>
      </div>

      <div class="receipt-meta-box">
        <div class="caption muted" style="text-transform: uppercase; font-weight: 700; margin-bottom: 0.45rem;">Session Details</div>
        <div><strong>Appointment:</strong> <span class="tabular">#<?= $apptId ?></span></div>
        <div style="margin-top: 0.2rem;"><strong>Scheduled:</strong> <?= e((string)($rec['formatted_date'] ?? '')) ?> (<?= e((string)($rec['time_coverage'] ?? '')) ?>)</div>
        <?php if (!empty($rec['assigned_employee_display']) && $rec['assigned_employee_display'] !== 'No participants yet'): ?>
          <div style="margin-top: 0.2rem;"><strong>Grooming Staff:</strong> <?= e((string)$rec['assigned_employee_display']) ?></div>
        <?php endif; ?>
        <div style="margin-top: 0.2rem;"><strong>Processed By:</strong> <?= e((string)($billedByName ?? 'Grooming Receptionist')) ?></div>
      </div>
    </section>

    <section aria-label="Itemized Services">
      <div style="overflow-x: auto;">
        <table style="width: 100%; border-collapse: collapse; font-size: 0.9rem;">
          <thead>
            <tr style="border-bottom: 1.5px solid var(--border, #d1d5db); text-align: left; background: var(--surface-alt, #f9fafb);">
              <th style="padding: 0.65rem 0.75rem;">Service</th>
              <th style="padding: 0.65rem 0.75rem; text-align: center;">Qty</th>
              <th style="padding: 0.65rem 0.75rem; text-align: right;">Unit Price</th>
              <th style="padding: 0.65rem 0.75rem; text-align: right;">Discount / Adjustment</th>
              <th style="padding: 0.65rem 0.75rem; text-align: right;">Amount</th>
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
              <tr style="border-bottom: 1px solid var(--border, #e5e7eb);">
                <td style="padding: 0.7rem 0.75rem;">
                  <strong><?= e((string)($it['service_name'] ?? 'Grooming Service')) ?></strong>
                  <?php if (!empty($it['is_package'])): ?>
                    <span class="meta-label">Package</span>
                  <?php endif; ?>
                  <?php if ($reason !== ''): ?>
                    <div class="caption muted" style="margin-top: 0.15rem;">Note: <?= e($reason) ?></div>
                  <?php endif; ?>
                </td>
                <td class="tabular" style="padding: 0.7rem 0.75rem; text-align: center;"><?= max(1, (int)($it['quantity'] ?? 1)) ?></td>
                <td class="tabular" style="padding: 0.7rem 0.75rem; text-align: right;">₱<?= number_format($origUnit, 2) ?></td>
                <td class="tabular" style="padding: 0.7rem 0.75rem; text-align: right;">
                  <?php if ($isWaived): ?>
                    <span class="status ok">Waived (₱0.00)</span>
                    <?php if ($discAmt > 0): ?>
                      <div class="caption muted">-₱<?= number_format($discAmt, 2) ?></div>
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
                <td class="tabular" style="padding: 0.7rem 0.75rem; text-align: right; font-weight: 700;">
                  ₱<?= number_format($netSub, 2) ?>
                </td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    </section>

    <section class="receipt-totals" aria-label="Totals">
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
      <div class="receipt-totals-row" style="margin-top: 0.35rem; font-size: 0.85rem;">
        <span class="muted">Payment Method</span>
        <span style="font-weight: 600;"><?= e($paymentMethodLabel) ?></span>
      </div>
      <?php if ($isPaid): ?>
        <div class="receipt-totals-row" style="font-size: 0.85rem;">
          <span class="muted">Payment Received</span>
          <span class="tabular">₱<?= number_format($paymentReceived, 2) ?></span>
        </div>
        <div class="receipt-totals-row" style="font-size: 0.85rem;">
          <span class="muted">Change Given</span>
          <span class="tabular">₱<?= number_format($changeGiven, 2) ?></span>
        </div>
      <?php endif; ?>
    </section>

    <footer class="receipt-footer-note muted">
      <span>Thank you for trusting <?= e($bizName) ?> with your pet's care.</span>
      <span class="tabular">Ref: <?= e($docNumber) ?> · Appt #<?= $apptId ?></span>
    </footer>
  </article>
</div>
