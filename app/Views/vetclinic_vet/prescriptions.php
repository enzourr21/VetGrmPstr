<?php
/** @var array $vet */
/** @var array $filters */
/** @var array $prescriptions */
/** @var array $counts */
/** @var array $activeRecords */
use App\Core\CSRF;
use App\Services\VeterinarianClinicalService;

$statusFilter = (string)($filters['status'] ?? 'ACTIVE');
$q = (string)($filters['q'] ?? '');
?>
<section class="vet-shell" data-vet-workspace>
  <header class="vet-page-head" data-vet-stagger>
    <div class="vet-page-head-main">
      <p class="vet-eyebrow">Veterinary Clinic · Therapeutics</p>
      <h1>Prescriptions</h1>
      <p class="vet-subtitle">Issue and review veterinarian-authorized prescriptions while preserving full prescription history.</p>
    </div>
    <?php if (empty($vet['is_oversight'])): ?>
      <div class="vet-page-actions">
        <?php if ($activeRecords !== []): ?>
          <button type="button" class="vet-btn vet-btn-primary" data-open-modal="modal-quick-issue-rx">
            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><line x1="12" y1="5" x2="12" y2="19"></line><line x1="5" y1="12" x2="19" y2="12"></line></svg>
            <span>Issue Prescription</span>
          </button>
        <?php else: ?>
          <a href="/vetclinic/vet/medical-records/new" class="vet-btn vet-btn-primary">Start Chart to Prescribe</a>
        <?php endif; ?>
      </div>
    <?php endif; ?>
  </header>

  <div class="vet-status-strip" role="tablist" aria-label="Filter prescriptions by status" data-vet-stagger>
    <a href="/vetclinic/vet/prescriptions?status=ACTIVE&amp;q=<?= urlencode($q) ?>"
       class="vet-status-tab <?= $statusFilter === 'ACTIVE' ? 'is-active' : '' ?>" role="tab" aria-selected="<?= $statusFilter === 'ACTIVE' ? 'true' : 'false' ?>">
      <span class="vet-dot dot-finalized" aria-hidden="true"></span>
      <span>Active</span>
      <span class="vet-count-pill tabular"><?= (int)$counts['ACTIVE'] ?></span>
    </a>
    <a href="/vetclinic/vet/prescriptions?status=COMPLETED&amp;q=<?= urlencode($q) ?>"
       class="vet-status-tab <?= $statusFilter === 'COMPLETED' ? 'is-active' : '' ?>" role="tab" aria-selected="<?= $statusFilter === 'COMPLETED' ? 'true' : 'false' ?>">
      <span class="vet-dot dot-in-progress" aria-hidden="true"></span>
      <span>Completed</span>
      <span class="vet-count-pill tabular"><?= (int)$counts['COMPLETED'] ?></span>
    </a>
    <a href="/vetclinic/vet/prescriptions?status=DISCONTINUED&amp;q=<?= urlencode($q) ?>"
       class="vet-status-tab <?= $statusFilter === 'DISCONTINUED' ? 'is-active' : '' ?>" role="tab" aria-selected="<?= $statusFilter === 'DISCONTINUED' ? 'true' : 'false' ?>">
      <span class="vet-dot dot-revised" aria-hidden="true"></span>
      <span>Discontinued</span>
      <span class="vet-count-pill tabular"><?= (int)$counts['DISCONTINUED'] ?></span>
    </a>
    <a href="/vetclinic/vet/prescriptions?status=&amp;q=<?= urlencode($q) ?>"
       class="vet-status-tab <?= $statusFilter === '' ? 'is-active' : '' ?>" role="tab" aria-selected="<?= $statusFilter === '' ? 'true' : 'false' ?>">
      <span>All History</span>
      <span class="vet-count-pill tabular"><?= (int)$counts['total'] ?></span>
    </a>
  </div>

  <section class="vet-panel" data-vet-stagger>
    <form method="get" action="/vetclinic/vet/prescriptions" class="vet-filter-bar">
      <input type="hidden" name="status" value="<?= e($statusFilter) ?>">
      <div class="vet-search-field">
        <svg class="vet-search-icon" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="11" cy="11" r="8"></circle><line x1="21" y1="21" x2="16.65" y2="16.65"></line></svg>
        <input type="search" name="q" value="<?= e($q) ?>" placeholder="Search Rx #, medication, patient, owner, or chart #..." aria-label="Search prescriptions">
      </div>
      <button type="submit" class="vet-btn vet-btn-secondary" data-vet-submit>Search</button>
      <?php if ($q !== ''): ?>
        <a href="/vetclinic/vet/prescriptions?status=<?= urlencode($statusFilter) ?>" class="vet-btn vet-btn-ghost">Reset</a>
      <?php endif; ?>
    </form>

    <?php if ($prescriptions === []): ?>
      <div class="vet-empty">
        <p class="vet-empty-title">No prescriptions found in this view</p>
        <p class="vet-empty-body">Veterinarian-issued prescriptions require an active clinical medical record and remain permanently logged for patient safety.</p>
      </div>
    <?php else: ?>
      <div class="vet-table-wrap">
        <table class="vet-table">
          <thead>
            <tr>
              <th>Rx &amp; Medication</th>
              <th>Patient &amp; Chart</th>
              <th>Regimen &amp; Instructions</th>
              <th>Prescriber</th>
              <th>Status</th>
              <th class="vet-th-actions">Action</th>
            </tr>
          </thead>
          <tbody>
            <?php foreach ($prescriptions as $rx):
              $rxSt = (string)$rx['rx_status'];
            ?>
              <tr>
                <td data-label="Medication">
                  <div class="vet-cell-primary">
                    <span class="vet-code tabular"><?= e($rx['prescription_number']) ?></span>
                    <?= e($rx['medication_name']) ?><?= !empty($rx['strength']) ? ' ' . e($rx['strength']) : '' ?>
                  </div>
                  <div class="vet-cell-sub tabular">Issued <?= e(date('M j, Y', strtotime((string)$rx['issued_at']))) ?></div>
                </td>
                <td data-label="Patient &amp; Chart">
                  <a href="/vetclinic/vet/patients/<?= (int)$rx['pet_id'] ?>" class="vet-cell-primary vet-inline-link"><?= e($rx['pet_name']) ?></a>
                  <div class="vet-cell-sub">
                    <a href="/vetclinic/vet/medical-records/<?= (int)$rx['medical_record_id'] ?>#prescriptions-section" class="vet-code-link tabular"><?= e($rx['record_number']) ?></a>
                    · <?= e($rx['owner_name']) ?>
                  </div>
                </td>
                <td data-label="Regimen">
                  <div class="vet-cell-primary">
                    <?= e($rx['dosage']) ?> · <?= e($rx['route']) ?> · <?= e($rx['frequency']) ?> · <?= e($rx['duration']) ?>
                  </div>
                  <div class="vet-cell-sub">
                    <?= e(mb_strimwidth((string)$rx['instructions'], 0, 110, '…')) ?>
                    <?php if (!empty($rx['status_reason'])): ?>
                      <br><strong>Note:</strong> <?= e($rx['status_reason']) ?>
                    <?php endif; ?>
                  </div>
                </td>
                <td data-label="Prescriber">
                  <div class="vet-cell-primary"><?= e($rx['prescriber_name'] ?: 'Veterinarian') ?></div>
                  <div class="vet-cell-sub">Refills: <?= (int)$rx['refills_allowed'] ?></div>
                </td>
                <td data-label="Status">
                  <span class="vet-status vet-status-rx-<?= strtolower($rxSt) ?>">
                    <?= e(VeterinarianClinicalService::statusLabel($rxSt)) ?>
                  </span>
                </td>
                <td class="vet-td-actions">
                  <?php if ($rxSt === 'ACTIVE' && empty($vet['is_oversight'])): ?>
                    <button
                      type="button"
                      class="vet-btn vet-btn-secondary vet-btn-sm"
                      data-open-rx-status-modal
                      data-rx-id="<?= (int)$rx['prescription_id'] ?>"
                      data-rx-label="<?= e($rx['prescription_number'] . ' · ' . $rx['medication_name'] . ' (' . $rx['pet_name'] . ')') ?>"
                      data-return-to="/vetclinic/vet/prescriptions?status=<?= urlencode($statusFilter) ?>"
                    >
                      Update
                    </button>
                  <?php else: ?>
                    <a href="/vetclinic/vet/medical-records/<?= (int)$rx['medical_record_id'] ?>#prescriptions-section" class="vet-btn vet-btn-ghost vet-btn-sm">Chart</a>
                  <?php endif; ?>
                </td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    <?php endif; ?>
  </section>

  <!-- Modal: Quick Issue Prescription -->
  <?php if ($activeRecords !== []): ?>
  <div class="vet-modal-backdrop" id="modal-quick-issue-rx" hidden role="dialog" aria-modal="true" aria-labelledby="modal-qrx-title">
    <div class="vet-modal vet-modal-lg">
      <div class="vet-modal-head">
        <h3 id="modal-qrx-title">Issue Veterinarian Prescription</h3>
        <button type="button" class="vet-modal-close" data-close-modal aria-label="Close modal">&times;</button>
      </div>
      <form method="post" action="/vetclinic/vet/medical-records/0/prescriptions" class="vet-modal-form" data-vet-form data-dynamic-record-form="/vetclinic/vet/medical-records/{id}/prescriptions">
        <?= CSRF::field() ?>
        <input type="hidden" name="return_to" value="/vetclinic/vet/prescriptions?status=ACTIVE">
        <div class="vet-field">
          <label for="qrx_record_combo">Open Medical Record <span class="vet-req" aria-hidden="true">*</span></label>
          <div class="vet-combobox" data-vet-combobox>
            <input type="hidden" name="medical_record_id" value="" data-combo-value required>
            <input type="text" id="qrx_record_combo" class="vet-input" placeholder="Search open chart # or patient..." autocomplete="off" role="combobox" aria-expanded="false" data-combo-input>
            <div class="vet-combo-panel" role="listbox" hidden data-combo-panel>
              <div class="vet-combo-options" data-combo-options>
                <?php foreach ($activeRecords as $ar):
                  $lbl = $ar['record_number'] . ' · ' . $ar['pet_name'] . ' (' . $ar['owner_name'] . ')';
                ?>
                  <button type="button" class="vet-combo-option" role="option" data-combo-option data-value="<?= (int)$ar['medical_record_id'] ?>" data-label="<?= e($lbl) ?>">
                    <span class="vet-combo-opt-main"><span class="vet-code tabular"><?= e($ar['record_number']) ?></span> <?= e($ar['pet_name']) ?></span>
                    <span class="vet-combo-opt-sub"><?= e($ar['species']) ?> · Owner: <?= e($ar['owner_name']) ?></span>
                  </button>
                <?php endforeach; ?>
              </div>
              <p class="vet-combo-empty" hidden data-combo-empty>No matching open medical records.</p>
            </div>
          </div>
        </div>
        <div class="vet-form-grid vet-form-grid-2">
          <div class="vet-field">
            <label for="qrx_med">Medication Name <span class="vet-req" aria-hidden="true">*</span></label>
            <input type="text" id="qrx_med" name="medication_name" class="vet-input" required maxlength="200" placeholder="e.g., Meloxicam Oral Suspension">
          </div>
          <div class="vet-field">
            <label for="qrx_strength">Strength</label>
            <input type="text" id="qrx_strength" name="strength" class="vet-input" maxlength="80" placeholder="e.g., 1.5 mg/mL">
          </div>
        </div>
        <div class="vet-form-grid vet-form-grid-3">
          <div class="vet-field">
            <label for="qrx_dosage">Dosage <span class="vet-req" aria-hidden="true">*</span></label>
            <input type="text" id="qrx_dosage" name="dosage" class="vet-input" required maxlength="120" placeholder="e.g., 0.8 mL">
          </div>
          <div class="vet-field">
            <label for="qrx_route">Route</label>
            <select id="qrx_route" name="route" class="vet-select">
              <?php foreach (VeterinarianClinicalService::RX_ROUTES as $rt): ?>
                <option value="<?= e($rt) ?>"><?= e($rt) ?></option>
              <?php endforeach; ?>
            </select>
          </div>
          <div class="vet-field">
            <label for="qrx_freq">Frequency <span class="vet-req" aria-hidden="true">*</span></label>
            <input type="text" id="qrx_freq" name="frequency" class="vet-input" required maxlength="120" placeholder="e.g., Once daily (SID)">
          </div>
        </div>
        <div class="vet-form-grid vet-form-grid-3">
          <div class="vet-field">
            <label for="qrx_dur">Duration <span class="vet-req" aria-hidden="true">*</span></label>
            <input type="text" id="qrx_dur" name="duration" class="vet-input" required maxlength="120" placeholder="e.g., 5 days">
          </div>
          <div class="vet-field">
            <label for="qrx_qty">Quantity</label>
            <input type="text" id="qrx_qty" name="quantity" class="vet-input" maxlength="80" placeholder="e.g., 10 mL bottle">
          </div>
          <div class="vet-field">
            <label for="qrx_refills">Refills Allowed</label>
            <input type="number" id="qrx_refills" name="refills_allowed" min="0" max="12" value="0" class="vet-input tabular">
          </div>
        </div>
        <div class="vet-field">
          <label for="qrx_instr">Administration Instructions <span class="vet-req" aria-hidden="true">*</span></label>
          <textarea id="qrx_instr" name="instructions" rows="3" class="vet-textarea" required placeholder="Administer with meals. Discontinue and contact clinic if vomiting occurs..."></textarea>
        </div>
        <div class="vet-modal-actions">
          <button type="button" class="vet-btn vet-btn-ghost" data-close-modal>Cancel</button>
          <button type="submit" class="vet-btn vet-btn-primary" data-vet-submit>Issue Prescription</button>
        </div>
      </form>
    </div>
  </div>
  <?php endif; ?>

  <!-- Modal: Update Prescription Status -->
  <div class="vet-modal-backdrop" id="modal-rx-status" hidden role="dialog" aria-modal="true" aria-labelledby="modal-rx-status-title">
    <div class="vet-modal">
      <div class="vet-modal-head">
        <h3 id="modal-rx-status-title">Update Prescription Status</h3>
        <button type="button" class="vet-modal-close" data-close-modal aria-label="Close modal">&times;</button>
      </div>
      <form method="post" action="/vetclinic/vet/prescriptions/0/status" class="vet-modal-form" data-rx-status-form data-vet-form>
        <?= CSRF::field() ?>
        <input type="hidden" name="return_to" value="/vetclinic/vet/prescriptions?status=<?= urlencode($statusFilter) ?>" data-rx-return>
        <p class="vet-modal-sub" data-rx-modal-label></p>
        <div class="vet-field">
          <label for="rx_new_status">New Status</label>
          <select id="rx_new_status" name="rx_status" class="vet-select">
            <option value="COMPLETED">Completed (Course finished)</option>
            <option value="DISCONTINUED">Discontinued (Stopped early)</option>
          </select>
        </div>
        <div class="vet-field">
          <label for="rx_status_reason">Clinical Reason (required when discontinuing)</label>
          <textarea id="rx_status_reason" name="status_reason" rows="2" class="vet-textarea" placeholder="Document why this prescription is completed or discontinued..."></textarea>
        </div>
        <div class="vet-modal-actions">
          <button type="button" class="vet-btn vet-btn-ghost" data-close-modal>Cancel</button>
          <button type="submit" class="vet-btn vet-btn-primary" data-vet-submit>Confirm Update</button>
        </div>
      </form>
    </div>
  </div>
</section>
