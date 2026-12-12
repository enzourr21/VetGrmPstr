<div class="page-header">
  <div>
    <h1>My pets</h1>
    <p class="muted">Manage your registered pets' photos, profiles, breeds, weights, and care notes.</p>
  </div>
  <a class="btn" href="/pets/new">Add a pet</a>
</div>

<?php if (!$pets): ?>
  <div class="card">
    <h3>No pets registered yet</h3>
    <p class="muted" style="margin-bottom: 1rem;">You have not registered any pets yet. Add your pet to request veterinary or grooming appointments.</p>
    <a class="btn" href="/pets/new">Register your first pet</a>
  </div>
<?php else: ?>
<div class="grid">
<?php foreach ($pets as $p):
  $petImg = trim((string)($p['image_url'] ?? ''));
?>
  <article class="card overview-card pet-profile-card">
    <div>
      <div class="pet-card-media <?= $petImg !== '' ? 'has-image' : '' ?>">
        <?php if ($petImg !== ''): ?>
          <img src="<?= e($petImg) ?>" alt="<?= e($p['pet_name']) ?>" loading="lazy">
        <?php else: ?>
          <span class="pet-card-placeholder" aria-hidden="true">
            <svg width="32" height="32" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round">
              <circle cx="11" cy="4" r="2"></circle>
              <circle cx="18" cy="8" r="2"></circle>
              <circle cx="20" cy="16" r="2"></circle>
              <path d="M9 10a5 5 0 0 1 5 5v3.5a3.5 3.5 0 0 1-6.84 1.045Q6.52 17.48 4.46 16.84A3.5 3.5 0 0 1 5.5 10Z"></path>
            </svg>
          </span>
        <?php endif; ?>
      </div>
      <div class="pet-card-body">
        <div class="row" style="justify-content: space-between; margin-bottom: 0.4rem;">
          <h3 style="margin: 0;"><?= e($p['pet_name']) ?></h3>
          <span class="status"><?= e($p['species']) ?></span>
        </div>
        <p class="muted tabular"><?= e($p['breed'] ?: 'Breed not set') ?> · <?= e(ucfirst($p['sex'])) ?><?= $p['weight_kg'] ? ' · ' . e($p['weight_kg']) . ' kg' : '' ?></p>
        <?php if (!empty($p['notes'])): ?>
          <p class="caption" style="margin-top: 0.35rem;"><?= e($p['notes']) ?></p>
        <?php endif; ?>
      </div>
    </div>
    <div class="overview-card-footer pet-card-footer" style="display:flex;justify-content:space-between;align-items:center;gap:0.75rem;">
      <a class="action-link" href="/pets/<?= (int)$p['pet_id'] ?>/consultations">Medical History <span class="arrow" aria-hidden="true">&rarr;</span></a>
      <a class="action-link" href="/pets/<?= (int)$p['pet_id'] ?>/edit">Edit <span class="arrow" aria-hidden="true">&rarr;</span></a>
    </div>
  </article>
<?php endforeach; ?>
</div>
<?php endif; ?>
