<?php
/** @var array $vet */
/** @var array $filters */
/** @var array $diagnostics */
use App\Services\VeterinarianClinicalService;

$statusFilter = (string)($filters['status'] ?? 'PENDING_ALL');
?>
<?php if ($diagnostics === []): ?>
  <div class="vet-empty">
    <p class="vet-empty-title">No diagnostic tests match this view</p>
    <p class="vet-empty-body">
      <?= $statusFilter === 'PENDING_ALL' ? 'There are currently no pending laboratory or imaging orders.' : 'Diagnostic orders created from medical records appear here for result entry and clinical review.' ?>
    </p>
  </div>
<?php else: ?>
  <div class="vet-table-wrap">
    <table class="vet-table">
      <thead>
        <tr>
          <th>Diagnostic Test</th>
          <th>Patient &amp; Record</th>
          <th>Status</th>
          <th>Result / Review</th>
          <th class="vet-th-actions">Action</th>
        </tr>
      </thead>
      <tbody>
        <?php foreach ($diagnostics as $dg):
          $dSt = (string)$dg['status'];
        ?>
          <tr class="<?= !empty($dg['is_abnormal']) ? 'vet-row-abnormal' : '' ?>">
            <td data-label="Test">
              <div class="vet-cell-primary">
                <?= e($dg['test_name']) ?>
                <?php if (!empty($dg['is_abnormal'])): ?>
                  <span class="vet-flag-abnormal">Abnormal</span>
                <?php endif; ?>
              </div>
              <div class="vet-cell-sub">
                <?= e(VeterinarianClinicalService::DIAGNOSTIC_CATEGORIES[$dg['test_category']] ?? $dg['test_category']) ?>
                · Ordered <?= e(date('M j, Y g:i A', strtotime((string)$dg['ordered_at']))) ?>
              </div>
            </td>
            <td data-label="Patient &amp; Record">
              <a href="/vetclinic/vet/patients/<?= (int)$dg['pet_id'] ?>" class="vet-cell-primary vet-inline-link"><?= e($dg['pet_name']) ?></a>
              <div class="vet-cell-sub">
                <a href="/vet/clinical/consultations/<?= (int)$dg['medical_record_id'] ?>" class="vet-code-link tabular"><?= e($dg['record_number']) ?></a>
                · <?= e($dg['owner_name']) ?>
              </div>
            </td>
            <td data-label="Status">
              <span class="vet-status vet-status-diag-<?= strtolower($dSt) ?>">
                <?= e(VeterinarianClinicalService::statusLabel($dSt)) ?>
              </span>
            </td>
            <td data-label="Result">
              <?php if (!empty($dg['result_summary'])): ?>
                <div class="vet-cell-primary"><?= e(mb_strimwidth((string)$dg['result_summary'], 0, 96, '…')) ?></div>
                <div class="vet-cell-sub">
                  <?= !empty($dg['reviewed_at']) ? 'Reviewed by ' . e($dg['reviewed_by_name'] ?: 'Veterinarian') : 'Awaiting vet review' ?>
                </div>
              <?php else: ?>
                <span class="vet-muted">Awaiting result entry</span>
              <?php endif; ?>
            </td>
            <td class="vet-td-actions">
              <?php if (empty($vet['is_oversight'])): ?>
                <button
                  type="button"
                  class="vet-btn <?= in_array($dSt, ['PENDING', 'IN_PROGRESS'], true) ? 'vet-btn-primary' : 'vet-btn-secondary' ?> vet-btn-sm"
                  data-open-diag-modal
                  data-diag-id="<?= (int)$dg['diagnostic_test_id'] ?>"
                  data-diag-name="<?= e($dg['test_name'] . ' — ' . $dg['pet_name']) ?>"
                  data-diag-status="<?= e($dSt) ?>"
                  data-diag-summary="<?= e((string)($dg['result_summary'] ?? '')) ?>"
                  data-diag-ref="<?= e((string)($dg['reference_range'] ?? '')) ?>"
                  data-diag-interp="<?= e((string)($dg['clinical_interpretation'] ?? '')) ?>"
                  data-diag-abnormal="<?= !empty($dg['is_abnormal']) ? '1' : '0' ?>"
                >
                  <?= in_array($dSt, ['PENDING', 'IN_PROGRESS'], true) ? 'Enter Result' : 'Review' ?>
                </button>
              <?php else: ?>
                <a href="/vet/clinical/consultations/<?= (int)$dg['medical_record_id'] ?>" class="vet-btn vet-btn-ghost vet-btn-sm">Chart</a>
              <?php endif; ?>
            </td>
          </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>
<?php endif; ?>
