<?php
/** @var array $records */
use App\Services\VeterinarianClinicalService;
?>
<?php if ($records === []): ?>
  <div class="vet-empty">
    <p class="vet-empty-title">No medical records match these filters</p>
    <p class="vet-empty-body">Create a clinical chart to begin recording physical measurements, SOAP assessments, diagnostics, treatments, and prescriptions.</p>
  </div>
<?php else: ?>
  <div class="vet-table-wrap">
    <table class="vet-table">
      <thead>
        <tr>
          <th>Record</th>
          <th>Patient &amp; Owner</th>
          <th>Consultation Summary</th>
          <th>Status</th>
          <th>Attending Vet</th>
          <th class="vet-th-actions">Action</th>
        </tr>
      </thead>
      <tbody>
        <?php foreach ($records as $r):
          $rid = (int)$r['medical_record_id'];
          $st = (string)$r['record_status'];
        ?>
          <tr>
            <td data-label="Record">
              <a href="/vet/clinical/consultations/<?= $rid ?>" class="vet-code-link tabular"><?= e($r['record_number']) ?></a>
              <div class="vet-cell-sub tabular"><?= e(date('M j, Y', strtotime((string)$r['consultation_date']))) ?></div>
            </td>
            <td data-label="Patient &amp; Owner">
              <a href="/vetclinic/vet/patients/<?= (int)$r['pet_id'] ?>" class="vet-cell-primary vet-inline-link"><?= e($r['pet_name']) ?></a>
              <div class="vet-cell-sub"><?= e($r['species']) ?> · <?= e($r['owner_name']) ?></div>
            </td>
            <td data-label="Summary">
              <div class="vet-cell-primary"><?= e($r['chief_complaint'] ?: 'General Clinical Consultation') ?></div>
              <div class="vet-cell-sub">
                <?php if (!empty($r['soap_assessment'])): ?>
                  <?= e(mb_strimwidth((string)$r['soap_assessment'], 0, 88, '…')) ?>
                <?php else: ?>
                  Assessment not yet documented
                <?php endif; ?>
              </div>
            </td>
            <td data-label="Status">
              <span class="vet-status vet-status-<?= strtolower($st) ?>">
                <?= e(VeterinarianClinicalService::statusLabel($st, $r['finalization_type'] ?? null)) ?>
              </span>
              <?php if ((int)$r['revision_count'] > 0): ?>
                <div class="vet-cell-sub tabular">Rev #<?= (int)$r['revision_count'] ?></div>
              <?php elseif ((int)$r['pending_diagnostics'] > 0): ?>
                <div class="vet-cell-sub vet-text-warn tabular"><?= (int)$r['pending_diagnostics'] ?> lab<?= (int)$r['pending_diagnostics'] === 1 ? '' : 's' ?> pending</div>
              <?php endif; ?>
            </td>
            <td data-label="Attending Vet">
              <span><?= e($r['attending_name'] ?: 'Veterinarian') ?></span>
            </td>
            <td class="vet-td-actions">
              <a href="/vet/clinical/consultations/<?= $rid ?>" class="vet-btn <?= in_array($st, ['IN_PROGRESS', 'AWAITING_TEST_RESULTS'], true) ? 'vet-btn-primary' : 'vet-btn-secondary' ?> vet-btn-sm">
                <?= in_array($st, ['IN_PROGRESS', 'AWAITING_TEST_RESULTS'], true) ? 'Continue' : 'Open Chart' ?>
              </a>
            </td>
          </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>
<?php endif; ?>
