<?php
/** @var array $detail */
/** @var array|null $branch */
/** @var bool $isStaffViewer */

use App\Services\VetClinicalSettingsService;

$rec = $detail['record'];
$settings = $detail['settings'];
$tz = (string)($settings['timezone'] ?? 'Asia/Manila');
$prescriptions = array_values(array_filter(
    $detail['prescriptions'] ?? [],
    static function (array $rx): bool {
        $st = strtoupper((string)($rx['rx_status'] ?? 'ACTIVE'));
        return $st !== 'DISCONTINUED' && $st !== 'CANCELLED';
    }
));

$hasDischarge = trim((string)($rec['home_care_instructions'] ?? '')) !== ''
    || trim((string)($rec['warning_signs'] ?? '')) !== ''
    || trim((string)($rec['follow_up_instructions'] ?? '')) !== ''
    || !empty($rec['recommended_follow_up_date'])
    || !empty($rec['revisit_required']);

$issuedAtUtc = $rec['finalized_at'] ?? $rec['discharge_issued_at'] ?? $rec['header_display_at'];
$recordStatus = strtoupper((string)($rec['record_status'] ?? 'IN_PROGRESS'));
$isDraftSummary = !in_array($recordStatus, ['FINALIZED', 'REVISED'], true);
$finalizedByRole = !empty($rec['finalized_by_role'])
    ? (string)$rec['finalized_by_role']
    : (((string)($rec['finalization_type'] ?? '')) === 'NURSE_PROCEDURE' ? 'Vet Nurse' : 'Veterinarian');
$vetName = $rec['finalized_by_name'] ?? $rec['discharge_issued_by_name'] ?? $rec['attending_name'] ?? 'Attending Veterinarian';
$vetTitle = (!$isDraftSummary && !empty($rec['finalized_by_name']))
    ? $finalizedByRole
    : ($rec['attending_position'] ?? 'Licensed Veterinarian (DVM)');
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Digital Prescription &amp; Discharge — <?= e($rec['record_number']) ?></title>
<style>
  :root { --ink: #111827; --muted: #4b5563; --line: #d1d5db; --accent: #059669; }
  * { box-sizing: border-box; }
  body { font-family: system-ui, -apple-system, Segoe UI, Roboto, sans-serif; color: var(--ink); background: #f3f4f6; margin: 0; padding: 1.5rem; line-height: 1.45; }
  .sheet { position: relative; overflow: hidden; max-width: 820px; margin: 0 auto; background: #fff; border: 1px solid var(--line); border-radius: 10px; padding: 2rem; }
  .draft-banner { background: #fef3c7; border: 1px solid #f59e0b; color: #92400e; border-radius: 8px; padding: 0.6rem 0.9rem; margin-bottom: 1rem; font-size: 0.88rem; font-weight: 700; text-align: center; letter-spacing: 0.04em; text-transform: uppercase; position: relative; z-index: 2; }
  .draft-watermark { position: fixed; top: 50%; left: 50%; transform: translate(-50%, -50%) rotate(-32deg); font-size: 7.5rem; font-weight: 900; letter-spacing: 0.18em; color: rgba(185, 28, 28, 0.12); pointer-events: none; user-select: none; z-index: 1; white-space: nowrap; }
  .sheet > *:not(.draft-watermark) { position: relative; z-index: 2; }
  .toolbar { max-width: 820px; margin: 0 auto 1rem; display: flex; justify-content: space-between; align-items: center; }
  .btn { display: inline-block; padding: 0.55rem 1rem; border-radius: 8px; border: 1px solid var(--line); background: #fff; color: var(--ink); font-weight: 600; text-decoration: none; cursor: pointer; font-size: 0.9rem; }
  .btn-primary { background: var(--accent); color: #fff; border-color: var(--accent); }
  .clinic-head { display: flex; justify-content: space-between; align-items: flex-start; border-bottom: 2px solid var(--ink); padding-bottom: 1rem; margin-bottom: 1.25rem; gap: 1rem; }
  .clinic-head h1 { margin: 0 0 0.25rem; font-size: 1.4rem; }
  .muted { color: var(--muted); font-size: 0.88rem; }
  .meta-grid { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 0.75rem 1.5rem; padding: 0.85rem 1rem; background: #f9fafb; border: 1px solid var(--line); border-radius: 8px; margin-bottom: 1.5rem; font-size: 0.92rem; }
  .section { margin-bottom: 1.5rem; }
  .section h2 { margin: 0 0 0.65rem; font-size: 1.05rem; border-bottom: 1px solid var(--line); padding-bottom: 0.35rem; text-transform: uppercase; letter-spacing: 0.03em; }
  .rx-card { border: 1px solid var(--line); border-radius: 8px; padding: 0.9rem 1rem; margin-bottom: 0.75rem; page-break-inside: avoid; }
  .rx-head { display: flex; justify-content: space-between; align-items: center; gap: 0.5rem; flex-wrap: wrap; margin-bottom: 0.35rem; }
  .badge-pickup { display: inline-block; padding: 0.2rem 0.6rem; border-radius: 999px; background: #fef3c7; color: #92400e; border: 1px solid #f59e0b; font-weight: 700; font-size: 0.76rem; text-transform: uppercase; }
  .warn-box { background: #fef2f2; border: 1px solid #fecaca; border-radius: 8px; padding: 0.75rem 0.95rem; margin: 0.65rem 0; }
  .sig-block { margin-top: 2rem; padding-top: 1rem; border-top: 1px solid var(--line); display: flex; justify-content: space-between; align-items: flex-end; gap: 1rem; }
  @media print {
    body { background: #fff; padding: 0; }
    .toolbar { display: none !important; }
    .sheet { border: none; border-radius: 0; padding: 0; max-width: none; }
  }
</style>
</head>
<body>
  <div class="toolbar">
    <a class="btn" href="<?= $isStaffViewer ? '/vet/clinical/consultations/' . (int)$rec['medical_record_id'] : '/customer/consultations/' . (int)$rec['medical_record_id'] ?>">&larr; Back to Consultation</a>
    <button type="button" class="btn btn-primary" onclick="window.print()">Print / Save as PDF</button>
  </div>

  <main class="sheet">
    <?php if ($isDraftSummary): ?>
      <div class="draft-watermark" aria-hidden="true">DRAFT</div>
      <div class="draft-banner" role="status">DRAFT PREVIEW — ENCOUNTER NOT YET FINALIZED</div>
    <?php endif; ?>
    <header class="clinic-head">
      <div>
        <h1><?= e($settings['business_name']) ?></h1>
        <?php if ($branch): ?>
          <div class="muted"><?= e($branch['branch_name']) ?><?= !empty($branch['city']) ? ' · ' . e($branch['city']) : '' ?></div>
        <?php endif; ?>
        <div class="muted">
          <?= !empty($settings['contact_number']) ? 'Tel: ' . e($settings['contact_number']) : '' ?>
          <?= !empty($settings['business_email']) ? ' · ' . e($settings['business_email']) : '' ?>
        </div>
      </div>
      <div style="text-align:right;">
        <strong>Digital Prescription &amp; Discharge</strong>
        <div class="muted">Record: <strong><?= e($rec['record_number']) ?></strong></div>
        <div class="muted">Date: <?= e($rec['header_display_formatted']) ?></div>
        <div class="muted">Issued: <?= e(VetClinicalSettingsService::formatForClinic((string)$issuedAtUtc, $tz)) ?> (<?= e($tz) ?>)</div>
      </div>
    </header>

    <section class="meta-grid">
      <div>
        <div><strong>Patient:</strong> <?= e($rec['pet_name']) ?></div>
        <div><strong>Species / Breed:</strong> <?= e($rec['species']) ?><?= !empty($rec['breed']) ? ' · ' . e($rec['breed']) : '' ?></div>
        <div><strong>Sex:</strong> <?= e(ucfirst((string)($rec['sex'] ?? 'unknown'))) ?></div>
      </div>
      <div>
        <div><strong>Owner:</strong> <?= e($rec['owner_name']) ?></div>
        <?php if (!empty($rec['owner_phone'])): ?>
          <div><strong>Phone:</strong> <?= e($rec['owner_phone']) ?></div>
        <?php endif; ?>
        <?php if (!$isDraftSummary && !empty($rec['finalized_by_name'])): ?>
          <div><strong>Finalized by:</strong> <?= e($rec['finalized_by_name']) ?> · <?= e($finalizedByRole) ?></div>
        <?php else: ?>
          <div><strong>Clinician:</strong> <?= e($vetName) ?> <span class="muted">(<?= e($vetTitle) ?>)</span></div>
        <?php endif; ?>
      </div>
    </section>

    <?php if ($prescriptions !== []): ?>
      <section class="section">
        <h2>Rx — Prescribed Medications</h2>
        <?php foreach ($prescriptions as $rx): ?>
          <div class="rx-card">
            <div class="rx-head">
              <div>
                <strong><?= e($rx['medication_name']) ?></strong>
                <?= !empty($rx['strength']) ? '<span>(' . e($rx['strength']) . ')</span>' : '' ?>
                <span class="muted"> · <?= e($rx['prescription_number']) ?></span>
                <?php if (strtoupper((string)($rx['rx_status'] ?? 'ACTIVE')) === 'COMPLETED'): ?>
                  <span class="muted" style="font-weight:700;"> · [Completed]</span>
                <?php endif; ?>
              </div>
              <?php if (!empty($rx['is_clinic_pickup_only'])): ?>
                <span class="badge-pickup">Clinic Pickup Only</span>
              <?php endif; ?>
            </div>
            <div>
              <strong>Dosage &amp; Route:</strong> <?= e($rx['dosage']) ?> · <?= e($rx['route']) ?>
              &nbsp;|&nbsp; <strong>Frequency:</strong> <?= e($rx['frequency']) ?>
              &nbsp;|&nbsp; <strong>Duration:</strong> <?= e($rx['duration']) ?>
            </div>
            <?php if (!empty($rx['quantity']) || (int)($rx['refills_allowed'] ?? 0) > 0): ?>
              <div class="muted">
                <?= !empty($rx['quantity']) ? 'Quantity: ' . e($rx['quantity']) : '' ?>
                <?= (int)($rx['refills_allowed'] ?? 0) > 0 ? ' · Refills Allowed: ' . (int)$rx['refills_allowed'] : '' ?>
              </div>
            <?php endif; ?>
            <div style="margin-top:0.35rem;"><strong>Instructions:</strong> <?= nl2br(e($rx['instructions'])) ?></div>
            <?php if (!empty($rx['prescriber_name'])): ?>
              <div class="muted" style="margin-top:0.25rem;">Prescribed by <?= e($rx['prescriber_name']) ?></div>
            <?php endif; ?>
          </div>
        <?php endforeach; ?>
      </section>
    <?php endif; ?>

    <?php if ($hasDischarge): ?>
      <section class="section">
        <h2>Discharge &amp; Home Care Instructions</h2>
        <?php if (!empty($rec['home_care_instructions'])): ?>
          <p><strong>Home Care:</strong><br><?= nl2br(e($rec['home_care_instructions'])) ?></p>
        <?php endif; ?>
        <?php if (!empty($rec['warning_signs'])): ?>
          <div class="warn-box">
            <strong>Warning Signs — Return or Contact the Clinic Immediately If Observed:</strong><br>
            <?= nl2br(e($rec['warning_signs'])) ?>
          </div>
        <?php endif; ?>
        <?php if (!empty($rec['follow_up_instructions']) || !empty($rec['recommended_follow_up_date']) || !empty($rec['revisit_required'])): ?>
          <p>
            <strong>Follow-Up Plan:</strong><br>
            <?= nl2br(e($rec['follow_up_instructions'] ?? '')) ?>
            <?php if (!empty($rec['recommended_follow_up_date'])): ?>
              <br><strong>Recommended Follow-Up Date:</strong> <?= e($rec['recommended_follow_up_date']) ?>
            <?php endif; ?>
            <?php if (!empty($rec['revisit_required'])): ?>
              <br><em>A follow-up revisit is recommended by your Veterinarian.</em>
            <?php endif; ?>
          </p>
        <?php endif; ?>
      </section>
    <?php endif; ?>

    <footer class="sig-block">
      <div>
        <?php if (!$isDraftSummary && !empty($rec['finalized_by_name'])): ?>
          <strong>Finalized by <?= e($rec['finalized_by_name']) ?> · <?= e($finalizedByRole) ?></strong>
        <?php else: ?>
          <strong><?= e($vetName) ?></strong>
          <div class="muted"><?= e($vetTitle) ?></div>
        <?php endif; ?>
      </div>
      <div class="muted" style="text-align:right;">
        <?= e($settings['business_name']) ?><br>
        Digital Clinical Document · <?= e($rec['record_number']) ?>
      </div>
    </footer>
  </main>
</body>
</html>
