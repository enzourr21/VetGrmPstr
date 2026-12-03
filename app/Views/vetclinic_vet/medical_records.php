<?php
/** @var array $vet */
/** @var array $filters */
/** @var array $records */
/** @var array $counts */
use App\Services\VeterinarianClinicalService;

$statusFilter = (string)($filters['status'] ?? '');
$q = (string)($filters['q'] ?? '');
$dateFrom = (string)($filters['date_from'] ?? '');
$dateTo = (string)($filters['date_to'] ?? '');
$mineOnly = !empty($filters['mine']);
?>
<section class="vet-shell" data-vet-workspace>
  <header class="vet-page-head" data-vet-stagger>
    <div class="vet-page-head-main">
      <p class="vet-eyebrow">Veterinary Clinic · Clinical Documentation</p>
      <h1>Medical Records</h1>
      <p class="vet-subtitle">Create, update, finalize, and audit clinical charts across the Veterinary Clinic.</p>
    </div>
    <?php if (empty($vet['is_oversight'])): ?>
      <div class="vet-page-actions">
        <a href="/vetclinic/vet/medical-records/new" class="vet-btn vet-btn-primary">
          <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><line x1="12" y1="5" x2="12" y2="19"></line><line x1="5" y1="12" x2="19" y2="12"></line></svg>
          <span>New Medical Record</span>
        </a>
      </div>
    <?php endif; ?>
  </header>

  <!-- Status Filter Strip -->
  <div class="vet-status-strip" role="tablist" aria-label="Filter medical records by clinical status" data-vet-stagger>
    <a href="/vetclinic/vet/medical-records?q=<?= urlencode($q) ?>&amp;mine=<?= $mineOnly ? '1' : '' ?>"
       class="vet-status-tab <?= $statusFilter === '' ? 'is-active' : '' ?>" role="tab" aria-selected="<?= $statusFilter === '' ? 'true' : 'false' ?>">
      <span>All Records</span>
      <span class="vet-count-pill tabular"><?= (int)$counts['total'] ?></span>
    </a>
    <a href="/vetclinic/vet/medical-records?status=IN_PROGRESS&amp;q=<?= urlencode($q) ?>&amp;mine=<?= $mineOnly ? '1' : '' ?>"
       class="vet-status-tab <?= $statusFilter === 'IN_PROGRESS' ? 'is-active' : '' ?>" role="tab" aria-selected="<?= $statusFilter === 'IN_PROGRESS' ? 'true' : 'false' ?>">
      <span class="vet-dot dot-in-progress" aria-hidden="true"></span>
      <span>In Progress</span>
      <span class="vet-count-pill tabular"><?= (int)$counts['IN_PROGRESS'] ?></span>
    </a>
    <a href="/vetclinic/vet/medical-records?status=AWAITING_TEST_RESULTS&amp;q=<?= urlencode($q) ?>&amp;mine=<?= $mineOnly ? '1' : '' ?>"
       class="vet-status-tab <?= $statusFilter === 'AWAITING_TEST_RESULTS' ? 'is-active' : '' ?>" role="tab" aria-selected="<?= $statusFilter === 'AWAITING_TEST_RESULTS' ? 'true' : 'false' ?>">
      <span class="vet-dot dot-awaiting" aria-hidden="true"></span>
      <span>Awaiting Results</span>
      <span class="vet-count-pill tabular"><?= (int)$counts['AWAITING_TEST_RESULTS'] ?></span>
    </a>
    <a href="/vetclinic/vet/medical-records?status=FINALIZED&amp;q=<?= urlencode($q) ?>&amp;mine=<?= $mineOnly ? '1' : '' ?>"
       class="vet-status-tab <?= $statusFilter === 'FINALIZED' ? 'is-active' : '' ?>" role="tab" aria-selected="<?= $statusFilter === 'FINALIZED' ? 'true' : 'false' ?>">
      <span class="vet-dot dot-finalized" aria-hidden="true"></span>
      <span>Finalized</span>
      <span class="vet-count-pill tabular"><?= (int)$counts['FINALIZED'] ?></span>
    </a>
    <a href="/vetclinic/vet/medical-records?status=REVISED&amp;q=<?= urlencode($q) ?>&amp;mine=<?= $mineOnly ? '1' : '' ?>"
       class="vet-status-tab <?= $statusFilter === 'REVISED' ? 'is-active' : '' ?>" role="tab" aria-selected="<?= $statusFilter === 'REVISED' ? 'true' : 'false' ?>">
      <span class="vet-dot dot-revised" aria-hidden="true"></span>
      <span>Revised</span>
      <span class="vet-count-pill tabular"><?= (int)$counts['REVISED'] ?></span>
    </a>
  </div>

  <section class="vet-panel" data-vet-stagger>
    <form method="get" action="/vetclinic/vet/medical-records" class="vet-filter-bar vet-filter-bar-wrap">
      <?php if ($statusFilter !== ''): ?>
        <input type="hidden" name="status" value="<?= e($statusFilter) ?>">
      <?php endif; ?>
      <div class="vet-search-field">
        <svg class="vet-search-icon" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="11" cy="11" r="8"></circle><line x1="21" y1="21" x2="16.65" y2="16.65"></line></svg>
        <input type="search" name="q" value="<?= e($q) ?>" placeholder="Search record #, patient, owner, complaint, or assessment..." aria-label="Search medical records">
      </div>
      <div class="vet-date-pair">
        <input type="date" name="date_from" value="<?= e($dateFrom) ?>" aria-label="From date" class="vet-input-date">
        <span class="vet-date-sep" aria-hidden="true">to</span>
        <input type="date" name="date_to" value="<?= e($dateTo) ?>" aria-label="To date" class="vet-input-date">
      </div>
      <?php if ($vet['employee_id'] !== null): ?>
        <label class="vet-check-inline">
          <input type="checkbox" name="mine" value="1" <?= $mineOnly ? 'checked' : '' ?>>
          <span>My charts only</span>
        </label>
      <?php endif; ?>
      <button type="submit" class="vet-btn vet-btn-secondary" data-vet-submit>Filter</button>
      <?php if ($q !== '' || $dateFrom !== '' || $dateTo !== '' || $mineOnly || $statusFilter !== ''): ?>
        <a href="/vetclinic/vet/medical-records" class="vet-btn vet-btn-ghost">Reset</a>
      <?php endif; ?>
    </form>

    <?php if ($records === []): ?>
      <div class="vet-empty">
        <p class="vet-empty-title">No medical records match these filters</p>
        <p class="vet-empty-body">Create a clinical chart to begin recording physical measurements, SOAP assessments, diagnostics, treatments, and prescriptions.</p>
        <div class="vet-empty-actions">
          <a href="/vetclinic/vet/medical-records/new" class="vet-btn vet-btn-primary vet-btn-sm">Create Medical Record</a>
        </div>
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
                  <a href="/vetclinic/vet/medical-records/<?= $rid ?>" class="vet-code-link tabular"><?= e($r['record_number']) ?></a>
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
                    <?= e(VeterinarianClinicalService::statusLabel($st)) ?>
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
                  <a href="/vetclinic/vet/medical-records/<?= $rid ?>" class="vet-btn <?= in_array($st, ['IN_PROGRESS', 'AWAITING_TEST_RESULTS'], true) ? 'vet-btn-primary' : 'vet-btn-secondary' ?> vet-btn-sm">
                    <?= in_array($st, ['IN_PROGRESS', 'AWAITING_TEST_RESULTS'], true) ? 'Continue' : 'View / Revise' ?>
                  </a>
                </td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    <?php endif; ?>
  </section>
</section>
