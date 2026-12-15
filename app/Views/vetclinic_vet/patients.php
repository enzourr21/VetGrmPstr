<?php
/** @var array $vet */
/** @var string $scope */
/** @var string $q */
/** @var string $speciesFilter */
/** @var array $directory */
use App\Services\VeterinarianClinicalService;

$patients = $directory['patients'];
$speciesList = $directory['species_list'];
$isAssistant = !empty($vet['is_assistant']);
$canWrite = empty($vet['is_oversight']) && !$isAssistant;
?>
<section class="vet-shell" data-vet-workspace>
  <header class="vet-page-head" data-vet-stagger>
    <div class="vet-page-head-main">
      <h1>Patients</h1>
    </div>
  </header>

  <section class="vet-panel" id="vet-patients-panel" data-vet-stagger>
    <div class="vet-tabs-bar">
      <div class="vet-segmented" role="tablist" aria-label="Veterinary Clinic patient filter">
        <a href="/vetclinic/vet/patients?scope=clinic&amp;q=<?= urlencode($q) ?>&amp;species=<?= urlencode($speciesFilter) ?>"
           class="vet-seg-item <?= $scope === 'clinic' ? 'is-active' : '' ?>" role="tab" aria-selected="<?= $scope === 'clinic' ? 'true' : 'false' ?>">
          <?= $isAssistant ? 'My Involved Patients' : 'All Clinic Patients' ?> <span class="vet-count-pill tabular"><?= (int)$directory['clinic_count'] ?></span>
        </a>
        <a href="/vetclinic/vet/patients?scope=active_care&amp;q=<?= urlencode($q) ?>&amp;species=<?= urlencode($speciesFilter) ?>"
           class="vet-seg-item <?= $scope === 'active_care' ? 'is-active' : '' ?>" role="tab" aria-selected="<?= $scope === 'active_care' ? 'true' : 'false' ?>">
          Active Care <span class="vet-count-pill tabular"><?= (int)($directory['active_care_count'] ?? 0) ?></span>
        </a>
      </div>
    </div>

    <form method="get" action="/vetclinic/vet/patients" class="vet-filter-bar" id="vet-patients-filter-form">
      <input type="hidden" name="scope" value="<?= e($scope) ?>">
      <div class="vet-search-field">
        <svg class="vet-search-icon" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="11" cy="11" r="8"></circle><line x1="21" y1="21" x2="16.65" y2="16.65"></line></svg>
        <input type="search" name="q" value="<?= e($q) ?>" placeholder="Search by pet name, breed, owner name, or phone..." aria-label="Search patients" autocomplete="off">
      </div>
      <select name="species" aria-label="Filter by species" class="vet-select">
        <option value="">All species</option>
        <?php foreach ($speciesList as $sp): ?>
          <option value="<?= e($sp) ?>" <?= $speciesFilter === $sp ? 'selected' : '' ?>><?= e($sp) ?></option>
        <?php endforeach; ?>
      </select>
      <noscript><button type="submit" class="vet-btn vet-btn-secondary">Search</button></noscript>
    </form>

    <div id="vet-patients-results">
    <?php if ($patients === []): ?>
      <div class="vet-empty">
        <p class="vet-empty-title">
          <?= $scope === 'active_care' ? 'No patients currently in active care' : 'No Veterinary Clinic patients match these filters' ?>
        </p>
        <p class="vet-empty-body">
          <?php if ($isAssistant): ?>
            Patients appear here once you join their appointment via Appointment ID in Open Active Chart or initiate their walk-in intake.
          <?php elseif ($scope === 'active_care'): ?>
            Switch to <strong>All Clinic Patients</strong> to view patients with previous Veterinary Clinic history.
          <?php else: ?>
            Patients appear here once they have a Veterinary Clinic medical appointment or clinical medical record.
          <?php endif; ?>
        </p>
        <?php if ($scope === 'active_care'): ?>
          <div class="vet-empty-actions">
            <a href="/vetclinic/vet/patients?scope=clinic" class="vet-btn vet-btn-primary vet-btn-sm">View All Clinic Patients</a>
          </div>
        <?php endif; ?>
      </div>
    <?php else: ?>
      <div class="vet-table-wrap">
        <table class="vet-table">
          <thead>
            <tr>
              <th>Patient</th>
              <th>Owner</th>
              <?php if ($isAssistant): ?>
                <th>Demographics</th>
              <?php else: ?>
                <th>Clinical Activity</th>
                <th>Last Visit / Chart</th>
              <?php endif; ?>
              <th class="vet-th-actions">Actions</th>
            </tr>
          </thead>
          <tbody>
            <?php foreach ($patients as $p):
              $pid = (int)$p['pet_id'];
              $initials = strtoupper(substr((string)$p['pet_name'], 0, 2));
            ?>
              <tr>
                <td data-label="Patient">
                  <div class="vet-patient-cell">
                    <?php if (!empty($p['image_url'])): ?>
                      <img src="<?= e($p['image_url']) ?>" alt="<?= e($p['pet_name']) ?>" class="vet-pet-thumb" width="40" height="40" loading="lazy">
                    <?php else: ?>
                      <span class="vet-pet-avatar" aria-hidden="true"><?= e($initials) ?></span>
                    <?php endif; ?>
                    <div>
                      <a href="/vetclinic/vet/patients/<?= $pid ?>" class="vet-cell-primary vet-inline-link"><?= e($p['pet_name']) ?></a>
                      <div class="vet-cell-sub">
                        <?= e($p['species']) ?><?= !empty($p['breed']) ? ' · ' . e($p['breed']) : '' ?>
                        · <?= e(VeterinarianClinicalService::formatAge($p['date_of_birth'] ?? null)) ?>
                      </div>
                    </div>
                  </div>
                </td>
                <td data-label="Owner">
                  <div class="vet-cell-primary"><?= e($p['owner_name']) ?></div>
                  <div class="vet-cell-sub tabular"><?= e($p['owner_phone'] ?: ($p['owner_email'] ?: 'No contact on file')) ?></div>
                </td>
                <?php if ($isAssistant): ?>
                  <td data-label="Demographics">
                    <div class="vet-cell-primary"><?= e(ucfirst((string)($p['sex'] ?? 'unknown'))) ?></div>
                    <div class="vet-cell-sub tabular">
                      <?= isset($p['weight_kg']) && $p['weight_kg'] !== null ? e(number_format((float)$p['weight_kg'], 2)) . ' kg' : 'Weight not recorded' ?>
                    </div>
                  </td>
                <?php else: ?>
                  <td data-label="Clinical Activity">
                    <div class="vet-cell-primary tabular">
                      <?= (int)$p['record_count'] ?> chart<?= (int)$p['record_count'] === 1 ? '' : 's' ?>
                      · <?= (int)$p['vet_visit_count'] ?> visit<?= (int)$p['vet_visit_count'] === 1 ? '' : 's' ?>
                    </div>
                    <div class="vet-cell-sub tabular">
                      <?php if ((int)$p['pending_diagnostics'] > 0): ?>
                        <span class="vet-text-warn"><?= (int)$p['pending_diagnostics'] ?> pending lab<?= (int)$p['pending_diagnostics'] === 1 ? '' : 's' ?></span>
                      <?php else: ?>
                        <?= (int)$p['active_prescriptions'] ?> active Rx
                      <?php endif; ?>
                    </div>
                  </td>
                  <td data-label="Last Chart">
                    <?php if (!empty($p['last_record_date'])): ?>
                      <span class="tabular"><?= e(date('M j, Y', strtotime((string)$p['last_record_date']))) ?></span>
                    <?php else: ?>
                      <span class="vet-muted">No chart yet</span>
                    <?php endif; ?>
                  </td>
                <?php endif; ?>
                <td class="vet-td-actions">
                  <a href="/vetclinic/vet/patients/<?= $pid ?>" class="vet-btn vet-btn-secondary vet-btn-sm">Profile</a>
                  <?php if ($canWrite): ?>
                    <a href="/vetclinic/vet/appointments" class="vet-btn vet-btn-primary vet-btn-sm">Appointments</a>
                  <?php endif; ?>
                </td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    <?php endif; ?>
    </div>
  </section>
</section>

<script>
(function () {
  var panel = document.getElementById('vet-patients-panel');
  if (!panel) return;

  var timer = null;
  var activeController = null;

  function getForm() {
    return panel.querySelector('#vet-patients-filter-form');
  }

  function getResultsHost() {
    return panel.querySelector('#vet-patients-results');
  }

  function buildUrl() {
    var form = getForm();
    if (!form) return window.location.href;
    var params = new URLSearchParams(new FormData(form));
    return form.action + '?' + params.toString();
  }

  function syncTabLinks() {
    var form = getForm();
    if (!form) return;
    var searchInput = form.querySelector('input[name="q"]');
    var speciesSelect = form.querySelector('select[name="species"]');
    var qVal = searchInput ? searchInput.value : '';
    var spVal = speciesSelect ? speciesSelect.value : '';
    panel.querySelectorAll('.vet-tabs-bar a.vet-seg-item').forEach(function (link) {
      try {
        var u = new URL(link.href, window.location.origin);
        u.searchParams.set('q', qVal);
        u.searchParams.set('species', spVal);
        link.href = u.pathname + '?' + u.searchParams.toString();
      } catch (e) {}
    });
  }

  function loadUrl(url, mode, historyMode) {
    if (activeController && typeof activeController.abort === 'function') {
      activeController.abort();
    }
    activeController = typeof AbortController === 'function' ? new AbortController() : null;
    var targetEl = (mode === 'results' && getResultsHost()) ? getResultsHost() : panel;
    targetEl.style.opacity = '0.6';

    fetch(url, {
      method: 'GET',
      credentials: 'same-origin',
      signal: activeController ? activeController.signal : undefined,
      headers: { 'X-Requested-With': 'XMLHttpRequest' }
    })
      .then(function (resp) { return resp.text(); })
      .then(function (html) {
        var doc = new DOMParser().parseFromString(html, 'text/html');
        if (mode === 'panel') {
          var freshPanel = doc.getElementById('vet-patients-panel');
          if (freshPanel) {
            panel.innerHTML = freshPanel.innerHTML;
          }
        } else {
          var resultsHost = getResultsHost();
          var freshResults = doc.getElementById('vet-patients-results');
          if (resultsHost && freshResults) {
            resultsHost.innerHTML = freshResults.innerHTML;
          }
          syncTabLinks();
        }
        if (window.history) {
          if (historyMode === 'push' && typeof window.history.pushState === 'function') {
            window.history.pushState(null, '', url);
          } else if (historyMode === 'replace' && typeof window.history.replaceState === 'function') {
            window.history.replaceState(null, '', url);
          }
        }
      })
      .catch(function (err) {
        if (err && err.name === 'AbortError') return;
      })
      .finally(function () {
        targetEl.style.opacity = '';
        panel.style.opacity = '';
      });
  }

  function applyDynamicFilter() {
    syncTabLinks();
    loadUrl(buildUrl(), 'results', 'replace');
  }

  panel.addEventListener('click', function (e) {
    var tabLink = e.target.closest('.vet-tabs-bar a.vet-seg-item, .vet-empty-actions a[href^="/vetclinic/vet/patients"]');
    if (!tabLink || e.metaKey || e.ctrlKey || e.shiftKey || e.altKey) return;
    e.preventDefault();
    if (timer) clearTimeout(timer);
    loadUrl(tabLink.href, 'panel', 'push');
  });

  panel.addEventListener('submit', function (e) {
    var form = e.target;
    if (!form || form.id !== 'vet-patients-filter-form') return;
    e.preventDefault();
    if (timer) clearTimeout(timer);
    applyDynamicFilter();
  });

  panel.addEventListener('input', function (e) {
    var target = e.target;
    if (!target || target.name !== 'q' || !target.closest('#vet-patients-filter-form')) return;
    if (timer) clearTimeout(timer);
    timer = setTimeout(applyDynamicFilter, 220);
  });

  panel.addEventListener('search', function (e) {
    var target = e.target;
    if (!target || target.name !== 'q' || !target.closest('#vet-patients-filter-form')) return;
    if (timer) clearTimeout(timer);
    applyDynamicFilter();
  });

  panel.addEventListener('change', function (e) {
    var target = e.target;
    if (!target || target.name !== 'species' || !target.closest('#vet-patients-filter-form')) return;
    if (timer) clearTimeout(timer);
    applyDynamicFilter();
  });

  window.addEventListener('popstate', function () {
    if (window.location.pathname === '/vetclinic/vet/patients') {
      loadUrl(window.location.href, 'panel', 'none');
    }
  });
})();
</script>
