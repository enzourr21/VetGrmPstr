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
      <p class="vet-eyebrow">Veterinary Clinic · Patient Registry</p>
      <h1>Patients</h1>
      <p class="vet-subtitle">
        <?= $isAssistant
            ? 'Search Veterinary Clinic patients and view basic pet and owner demographics.'
            : 'Search Veterinary Clinic patients, review consultation history, and open medical records.' ?>
      </p>
    </div>
    <?php if ($canWrite): ?>
      <div class="vet-page-actions">
        <a href="/vet/clinical/check-in" class="vet-btn vet-btn-primary">
          <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><line x1="12" y1="5" x2="12" y2="19"></line><line x1="5" y1="12" x2="19" y2="12"></line></svg>
          <span>Start Consultation</span>
        </a>
      </div>
    <?php endif; ?>
  </header>

  <section class="vet-panel" data-vet-stagger>
    <div class="vet-tabs-bar">
      <div class="vet-segmented" role="tablist" aria-label="Veterinary Clinic patient filter">
        <a href="/vetclinic/vet/patients?scope=clinic&amp;q=<?= urlencode($q) ?>&amp;species=<?= urlencode($speciesFilter) ?>"
           class="vet-seg-item <?= $scope === 'clinic' ? 'is-active' : '' ?>" role="tab" aria-selected="<?= $scope === 'clinic' ? 'true' : 'false' ?>">
          All Clinic Patients <span class="vet-count-pill tabular"><?= (int)$directory['clinic_count'] ?></span>
        </a>
        <a href="/vetclinic/vet/patients?scope=active_care&amp;q=<?= urlencode($q) ?>&amp;species=<?= urlencode($speciesFilter) ?>"
           class="vet-seg-item <?= $scope === 'active_care' ? 'is-active' : '' ?>" role="tab" aria-selected="<?= $scope === 'active_care' ? 'true' : 'false' ?>">
          Active Care <span class="vet-count-pill tabular"><?= (int)($directory['active_care_count'] ?? 0) ?></span>
        </a>
      </div>
    </div>

    <form method="get" action="/vetclinic/vet/patients" class="vet-filter-bar">
      <input type="hidden" name="scope" value="<?= e($scope) ?>">
      <div class="vet-search-field">
        <svg class="vet-search-icon" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="11" cy="11" r="8"></circle><line x1="21" y1="21" x2="16.65" y2="16.65"></line></svg>
        <input type="search" name="q" value="<?= e($q) ?>" placeholder="Search by pet name, breed, owner name, or phone..." aria-label="Search patients">
      </div>
      <select name="species" aria-label="Filter by species" class="vet-select">
        <option value="">All species</option>
        <?php foreach ($speciesList as $sp): ?>
          <option value="<?= e($sp) ?>" <?= $speciesFilter === $sp ? 'selected' : '' ?>><?= e($sp) ?></option>
        <?php endforeach; ?>
      </select>
      <button type="submit" class="vet-btn vet-btn-secondary" data-vet-submit>Search</button>
      <?php if ($q !== '' || $speciesFilter !== ''): ?>
        <a href="/vetclinic/vet/patients?scope=<?= e($scope) ?>" class="vet-btn vet-btn-ghost">Reset</a>
      <?php endif; ?>
    </form>

    <?php if ($patients === []): ?>
      <div class="vet-empty">
        <p class="vet-empty-title">
          <?= $scope === 'active_care' ? 'No patients currently in active care' : 'No Veterinary Clinic patients match these filters' ?>
        </p>
        <p class="vet-empty-body">
          <?php if ($scope === 'active_care'): ?>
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
                    <a href="/vet/clinical/check-in?pet_id=<?= $pid ?>" class="vet-btn vet-btn-primary vet-btn-sm">Start Consultation</a>
                  <?php endif; ?>
                </td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    <?php endif; ?>
  </section>
</section>
