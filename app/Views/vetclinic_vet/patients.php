<?php
/** @var array $vet */
/** @var string $scope */
/** @var string $q */
/** @var string $speciesFilter */
/** @var array $directory */
use App\Services\VeterinarianClinicalService;

$patients = $directory['patients'];
$speciesList = $directory['species_list'];
?>
<section class="vet-shell" data-vet-workspace>
  <header class="vet-page-head" data-vet-stagger>
    <div class="vet-page-head-main">
      <p class="vet-eyebrow">Veterinary Clinic · Patient Registry</p>
      <h1>Patients</h1>
      <p class="vet-subtitle">Search patient charts, review consultation history, and open medical records.</p>
    </div>
    <div class="vet-page-actions">
      <a href="/vetclinic/vet/medical-records/new" class="vet-btn vet-btn-primary">
        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><line x1="12" y1="5" x2="12" y2="19"></line><line x1="5" y1="12" x2="19" y2="12"></line></svg>
        <span>New Medical Record</span>
      </a>
    </div>
  </header>

  <section class="vet-panel" data-vet-stagger>
    <div class="vet-tabs-bar">
      <div class="vet-segmented" role="tablist" aria-label="Patient directory scope">
        <a href="/vetclinic/vet/patients?scope=clinic&amp;q=<?= urlencode($q) ?>&amp;species=<?= urlencode($speciesFilter) ?>"
           class="vet-seg-item <?= $scope === 'clinic' ? 'is-active' : '' ?>" role="tab" aria-selected="<?= $scope === 'clinic' ? 'true' : 'false' ?>">
          Clinic Patients <span class="vet-count-pill tabular"><?= (int)$directory['clinic_count'] ?></span>
        </a>
        <a href="/vetclinic/vet/patients?scope=all&amp;q=<?= urlencode($q) ?>&amp;species=<?= urlencode($speciesFilter) ?>"
           class="vet-seg-item <?= $scope === 'all' ? 'is-active' : '' ?>" role="tab" aria-selected="<?= $scope === 'all' ? 'true' : 'false' ?>">
          All Registered Pets <span class="vet-count-pill tabular"><?= (int)$directory['all_count'] ?></span>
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
          <?= $scope === 'clinic' ? 'No Veterinary Clinic patients found yet' : 'No registered pets match your search' ?>
        </p>
        <p class="vet-empty-body">
          <?php if ($scope === 'clinic'): ?>
            Switch to <strong>All Registered Pets</strong> to open an initial Veterinary Clinic medical record for any registered patient.
          <?php else: ?>
            Try clearing your search query or species filter.
          <?php endif; ?>
        </p>
        <?php if ($scope === 'clinic'): ?>
          <div class="vet-empty-actions">
            <a href="/vetclinic/vet/patients?scope=all" class="vet-btn vet-btn-primary vet-btn-sm">Browse All Registered Pets</a>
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
              <th>Clinical Activity</th>
              <th>Last Visit / Chart</th>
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
                <td class="vet-td-actions">
                  <a href="/vetclinic/vet/patients/<?= $pid ?>" class="vet-btn vet-btn-secondary vet-btn-sm">Profile</a>
                  <a href="/vetclinic/vet/medical-records/new?pet_id=<?= $pid ?>" class="vet-btn vet-btn-primary vet-btn-sm">New Chart</a>
                </td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    <?php endif; ?>
  </section>
</section>
