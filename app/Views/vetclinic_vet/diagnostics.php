<?php
/** @var array $vet */
/** @var array $filters */
/** @var array $diagnostics */
/** @var array $counts */
/** @var array $activeRecords */
use App\Core\CSRF;
use App\Services\VeterinarianClinicalService;

$statusFilter = (string)($filters['status'] ?? 'PENDING_ALL');
$categoryFilter = (string)($filters['category'] ?? '');
$q = (string)($filters['q'] ?? '');
?>
<section class="vet-shell" data-vet-workspace>
  <header class="vet-page-head" data-vet-stagger>
    <div class="vet-page-head-main">
      <h1>Diagnostic Results</h1>
    </div>
    <?php if (empty($vet['is_oversight']) && $activeRecords !== []): ?>
      <div class="vet-page-actions">
        <button type="button" class="vet-btn vet-btn-primary" data-open-modal="modal-quick-order-diag">
          <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><line x1="12" y1="5" x2="12" y2="19"></line><line x1="5" y1="12" x2="19" y2="12"></line></svg>
          <span>Order Diagnostic Test</span>
        </button>
      </div>
    <?php endif; ?>
  </header>

  <div class="vet-status-strip" id="vet-diagnostics-tabs" role="tablist" aria-label="Filter diagnostic tests" data-vet-stagger>
    <a href="/vetclinic/vet/diagnostics?status=PENDING_ALL&amp;q=<?= urlencode($q) ?>"
       data-diag-tab-status="PENDING_ALL"
       class="vet-status-tab <?= $statusFilter === 'PENDING_ALL' ? 'is-active' : '' ?>" role="tab" aria-selected="<?= $statusFilter === 'PENDING_ALL' ? 'true' : 'false' ?>">
      <span class="vet-dot dot-awaiting" aria-hidden="true"></span>
      <span>Pending &amp; In Progress</span>
      <span class="vet-count-pill tabular"><?= (int)$counts['pending_all'] ?></span>
    </a>
    <a href="/vetclinic/vet/diagnostics?status=COMPLETED&amp;q=<?= urlencode($q) ?>"
       data-diag-tab-status="COMPLETED"
       class="vet-status-tab <?= $statusFilter === 'COMPLETED' ? 'is-active' : '' ?>" role="tab" aria-selected="<?= $statusFilter === 'COMPLETED' ? 'true' : 'false' ?>">
      <span class="vet-dot dot-finalized" aria-hidden="true"></span>
      <span>Completed</span>
      <span class="vet-count-pill tabular"><?= (int)$counts['COMPLETED'] ?></span>
    </a>
    <a href="/vetclinic/vet/diagnostics?status=ALL&amp;q=<?= urlencode($q) ?>"
       data-diag-tab-status="ALL"
       class="vet-status-tab <?= ($statusFilter === 'ALL' || $statusFilter === '') ? 'is-active' : '' ?>" role="tab" aria-selected="<?= ($statusFilter === 'ALL' || $statusFilter === '') ? 'true' : 'false' ?>">
      <span>All Orders</span>
      <span class="vet-count-pill tabular"><?= (int)$counts['total'] ?></span>
    </a>
  </div>

  <section class="vet-panel" data-vet-stagger>
    <form method="get"
          action="/vetclinic/vet/diagnostics"
          id="vet-diagnostics-filter-form"
          class="vet-filter-bar"
          data-async-form
          data-async-target="vet-diagnostics-results">
      <input type="hidden" name="status" value="<?= e($statusFilter) ?>">
      <div class="vet-search-field">
        <svg class="vet-search-icon" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="11" cy="11" r="8"></circle><line x1="21" y1="21" x2="16.65" y2="16.65"></line></svg>
        <input type="search"
               name="q"
               value="<?= e($q) ?>"
               data-default-value=""
               autocomplete="off"
               placeholder="Search test name, patient, owner, or record #..."
               aria-label="Search diagnostic tests">
      </div>
      <select name="category" data-default-value="" aria-label="Diagnostic category" class="vet-select">
        <option value="">All categories</option>
        <?php foreach (VeterinarianClinicalService::DIAGNOSTIC_CATEGORIES as $k => $lbl): ?>
          <option value="<?= e($k) ?>" <?= $categoryFilter === $k ? 'selected' : '' ?>><?= e($lbl) ?></option>
        <?php endforeach; ?>
      </select>
    </form>

    <div id="vet-diagnostics-results" data-async-region="vet-diagnostics-results">
      <?php require __DIR__ . '/_diagnostics_results.php'; ?>
    </div>
  </section>

  <!-- Modal: Enter / Review Diagnostic Result -->
  <div class="vet-modal-backdrop" id="modal-diag-result" hidden role="dialog" aria-modal="true" aria-labelledby="modal-diag-result-title">
    <div class="vet-modal vet-modal-lg">
      <div class="vet-modal-head">
        <h3 id="modal-diag-result-title" data-diag-modal-title>Enter Diagnostic Result</h3>
        <button type="button" class="vet-modal-close" data-close-modal aria-label="Close modal">&times;</button>
      </div>
      <form method="post" action="/vetclinic/vet/diagnostics/0/result" class="vet-modal-form" data-diag-result-form data-vet-form>
        <?= CSRF::field() ?>
        <input type="hidden" name="return_to" value="/vetclinic/vet/diagnostics?status=<?= urlencode($statusFilter) ?>">
        <div class="vet-form-grid vet-form-grid-2">
          <div class="vet-field">
            <label for="dr_status">Result Status</label>
            <select id="dr_status" name="status" class="vet-select" data-diag-field="status">
              <?php foreach (VeterinarianClinicalService::DIAGNOSTIC_STATUSES as $dst): ?>
                <option value="<?= e($dst) ?>"><?= e(VeterinarianClinicalService::statusLabel($dst)) ?></option>
              <?php endforeach; ?>
            </select>
          </div>
          <div class="vet-field">
            <label for="dr_ref">Reference Range</label>
            <input type="text" id="dr_ref" name="reference_range" class="vet-input" maxlength="255" data-diag-field="reference_range">
          </div>
        </div>
        <div class="vet-field">
          <label for="dr_summary">Result Summary / Findings <span class="vet-req" aria-hidden="true">*</span></label>
          <textarea id="dr_summary" name="result_summary" rows="3" class="vet-textarea" data-diag-field="result_summary"></textarea>
        </div>
        <div class="vet-field">
          <label for="dr_interp">Clinical Interpretation</label>
          <textarea id="dr_interp" name="clinical_interpretation" rows="2" class="vet-textarea" data-diag-field="clinical_interpretation"></textarea>
        </div>
        <div class="vet-check-row">
          <label class="vet-check-inline">
            <input type="checkbox" name="is_abnormal" value="1" data-diag-field="is_abnormal">
            <span>Flag as clinically abnormal</span>
          </label>
          <label class="vet-check-inline">
            <input type="checkbox" name="mark_reviewed" value="1" checked>
            <span>Mark veterinarian-reviewed</span>
          </label>
        </div>
        <div class="vet-modal-actions">
          <button type="button" class="vet-btn vet-btn-ghost" data-close-modal>Cancel</button>
          <button type="submit" class="vet-btn vet-btn-primary" data-vet-submit>Save Result</button>
        </div>
      </form>
    </div>
  </div>

  <!-- Modal: Quick Order Diagnostic Test linked to an active Medical Record -->
  <?php if ($activeRecords !== []): ?>
  <div class="vet-modal-backdrop" id="modal-quick-order-diag" hidden role="dialog" aria-modal="true" aria-labelledby="modal-qod-title">
    <div class="vet-modal">
      <div class="vet-modal-head">
        <h3 id="modal-qod-title">Order Diagnostic Test</h3>
        <button type="button" class="vet-modal-close" data-close-modal aria-label="Close modal">&times;</button>
      </div>
      <form method="post" action="/vetclinic/vet/medical-records/0/diagnostics" class="vet-modal-form" data-vet-form data-dynamic-record-form="/vetclinic/vet/medical-records/{id}/diagnostics">
        <?= CSRF::field() ?>
        <input type="hidden" name="return_to" value="/vetclinic/vet/diagnostics?status=PENDING_ALL">
        <div class="vet-field">
          <label for="qod_record_combo">Open Medical Record <span class="vet-req" aria-hidden="true">*</span></label>
          <div class="vet-combobox" data-vet-combobox>
            <input type="hidden" name="medical_record_id" value="" data-combo-value required>
            <input type="text" id="qod_record_combo" class="vet-input" placeholder="Search open chart # or patient..." autocomplete="off" role="combobox" aria-expanded="false" data-combo-input>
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
        <div class="vet-field">
          <label for="qod_name">Test Name <span class="vet-req" aria-hidden="true">*</span></label>
          <input type="text" id="qod_name" name="test_name" class="vet-input" required maxlength="200" placeholder="e.g., Chemistry Panel, Fecal Flotation">
        </div>
        <div class="vet-field">
          <label for="qod_cat">Category</label>
          <select id="qod_cat" name="test_category" class="vet-select">
            <?php foreach (VeterinarianClinicalService::DIAGNOSTIC_CATEGORIES as $k => $lbl): ?>
              <option value="<?= e($k) ?>"><?= e($lbl) ?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <label class="vet-check-inline">
          <input type="checkbox" name="mark_awaiting" value="1" checked>
          <span>Mark chart as Awaiting Test Results</span>
        </label>
        <div class="vet-modal-actions">
          <button type="button" class="vet-btn vet-btn-ghost" data-close-modal>Cancel</button>
          <button type="submit" class="vet-btn vet-btn-primary" data-vet-submit>Order Test</button>
        </div>
      </form>
    </div>
  </div>
  <?php endif; ?>

  <script>
  (function () {
    var tabsHost = document.getElementById('vet-diagnostics-tabs');
    var form = document.getElementById('vet-diagnostics-filter-form');
    if (!tabsHost || !form) return;

    var statusInput = form.querySelector('input[name="status"]');
    var modalReturnTo = document.querySelector('#modal-diag-result input[name="return_to"]');

    function setActiveTab(statusVal) {
      var normalized = statusVal || 'ALL';
      tabsHost.querySelectorAll('a.vet-status-tab').forEach(function (tab) {
        var tabStatus = tab.getAttribute('data-diag-tab-status') || '';
        var active = tabStatus === normalized;
        tab.classList.toggle('is-active', active);
        tab.setAttribute('aria-selected', active ? 'true' : 'false');
      });
      if (statusInput) {
        statusInput.value = normalized;
      }
      if (modalReturnTo) {
        modalReturnTo.value = '/vetclinic/vet/diagnostics?status=' + encodeURIComponent(normalized);
      }
    }

    function buildFilterUrl() {
      var params = new URLSearchParams();
      var fd = new FormData(form);
      fd.forEach(function (val, key) {
        var s = String(val || '').trim();
        if (s !== '') params.set(key, s);
      });
      var qs = params.toString();
      return form.action + (qs ? ('?' + qs) : '');
    }

    tabsHost.addEventListener('click', function (ev) {
      var link = ev.target.closest('a.vet-status-tab');
      if (!link || ev.metaKey || ev.ctrlKey || ev.shiftKey || ev.altKey) return;
      ev.preventDefault();
      var nextStatus = link.getAttribute('data-diag-tab-status') || 'PENDING_ALL';
      setActiveTab(nextStatus);
      var url = buildFilterUrl();
      if (window.PawCarinoUI && window.PawCarinoUI.async && typeof window.PawCarinoUI.async.loadRegion === 'function') {
        window.PawCarinoUI.async.loadRegion('vet-diagnostics-results', url, 'push');
      } else {
        window.location.href = url;
      }
    });

    window.addEventListener('popstate', function () {
      if (window.location.pathname === '/vetclinic/vet/diagnostics') {
        var sp = new URLSearchParams(window.location.search);
        setActiveTab(sp.get('status') || 'PENDING_ALL');
      }
    });
  })();
  </script>
</section>
