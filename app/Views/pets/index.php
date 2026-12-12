<div class="page-header">
  <div>
    <h1>My pets</h1>
    <p class="muted">Select a pet to view its medical history, or use the edit icon to update its profile.</p>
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
  $petId = (int)$p['pet_id'];
  $petImg = trim((string)($p['image_url'] ?? ''));
  $petPayload = [
      'pet_id' => $petId,
      'pet_name' => (string)($p['pet_name'] ?? ''),
      'species' => (string)($p['species'] ?? ''),
      'breed' => (string)($p['breed'] ?? ''),
      'sex' => (string)($p['sex'] ?? 'unknown'),
      'date_of_birth' => (string)($p['date_of_birth'] ?? ''),
      'weight_kg' => $p['weight_kg'] !== null ? (string)$p['weight_kg'] : '',
      'color_markings' => (string)($p['color_markings'] ?? ''),
      'notes' => (string)($p['notes'] ?? ''),
      'image_url' => $petImg,
  ];
?>
  <article class="card overview-card pet-profile-card pet-profile-card-interactive">
    <button
      type="button"
      class="pet-card-edit-btn"
      data-open-pet-edit
      data-pet="<?= e(json_encode($petPayload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) ?>"
      aria-label="Edit <?= e($p['pet_name']) ?>"
      title="Edit <?= e($p['pet_name']) ?>"
    >
      <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
        <path d="M12 20h9"></path>
        <path d="M16.5 3.5a2.121 2.121 0 0 1 3 3L7 19l-4 1 1-4Z"></path>
      </svg>
    </button>

    <a class="pet-card-link" href="/pets/<?= $petId ?>/consultations" aria-label="View medical and appointment history for <?= e($p['pet_name']) ?>">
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
      <div class="overview-card-footer pet-card-footer">
        <span class="action-link">View Medical History <span class="arrow" aria-hidden="true">&rarr;</span></span>
      </div>
    </a>
  </article>
<?php endforeach; ?>
</div>

<!-- Edit Pet Modal -->
<div class="pet-edit-modal-backdrop" id="pet-edit-modal" hidden role="dialog" aria-modal="true" aria-labelledby="pet-edit-modal-title">
  <div class="pet-edit-modal-dialog card">
    <div class="pet-edit-modal-head">
      <div>
        <h2 id="pet-edit-modal-title" style="margin:0; font-size:1.3rem;">Edit pet</h2>
        <p class="muted" style="margin:0.2rem 0 0; font-size:0.88rem;">Keep your pet's photo, species, breed, weight, and care notes accurate for our clinical and grooming teams.</p>
      </div>
      <button type="button" class="pet-edit-modal-close" data-close-pet-edit aria-label="Close edit modal">&times;</button>
    </div>

    <form method="post" action="/pets/0" enctype="multipart/form-data" id="pet-edit-modal-form" data-pet-form>
      <?= \App\Core\CSRF::field() ?>

      <div class="pet-photo-field">
        <div class="pet-photo-preview" data-modal-photo-preview>
          <img src="" alt="Pet photo preview" data-modal-photo-img hidden>
          <span class="pet-photo-placeholder" data-modal-photo-placeholder aria-hidden="true">
            <svg width="28" height="28" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
              <circle cx="11" cy="4" r="2"></circle>
              <circle cx="18" cy="8" r="2"></circle>
              <circle cx="20" cy="16" r="2"></circle>
              <path d="M9 10a5 5 0 0 1 5 5v3.5a3.5 3.5 0 0 1-6.84 1.045Q6.52 17.48 4.46 16.84A3.5 3.5 0 0 1 5.5 10Z"></path>
            </svg>
          </span>
        </div>
        <div class="pet-photo-controls">
          <div class="field-label-row">
            <label for="modal_pet_image" style="margin:0">Pet photo</label>
            <span class="label-optional">Optional</span>
          </div>
          <input id="modal_pet_image" name="pet_image" type="file" accept="image/jpeg,image/png,image/webp,image/gif" class="pet-photo-input" data-modal-photo-input>
          <p class="caption" style="margin: 0.3rem 0 0;">JPG, PNG, WebP, or GIF &middot; Max 5 MB</p>
          <label class="pet-photo-remove-label" data-modal-photo-remove-wrap hidden>
            <input type="checkbox" name="remove_image" value="1" data-modal-photo-remove>
            <span>Remove current photo</span>
          </label>
        </div>
      </div>

      <div class="form-grid-3">
        <div class="field">
          <div class="field-label-row">
            <label for="modal_pet_name" style="margin:0">Pet name</label>
          </div>
          <input id="modal_pet_name" name="pet_name" type="text" required>
        </div>
        <div class="field">
          <div class="field-label-row">
            <label for="modal_species" style="margin:0">Species</label>
          </div>
          <select id="modal_species" name="species" required>
            <option value="">Choose…</option>
            <?php foreach (\App\Controllers\PetController::SPECIES as $s): ?>
              <option value="<?= e($s) ?>"><?= e($s) ?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="field">
          <div class="field-label-row">
            <label for="modal_breed" style="margin:0">Breed</label>
            <span class="label-optional">Optional</span>
          </div>
          <input id="modal_breed" name="breed" type="text">
        </div>
      </div>

      <div class="form-grid-3" style="margin-top:0.85rem">
        <div class="field">
          <div class="field-label-row">
            <label for="modal_sex" style="margin:0">Sex</label>
          </div>
          <select id="modal_sex" name="sex">
            <?php foreach (['unknown','male','female'] as $s): ?>
              <option value="<?= $s ?>"><?= ucfirst($s) ?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="field">
          <div class="field-label-row">
            <label for="modal_date_of_birth" style="margin:0">Date of birth</label>
            <span class="label-optional">Optional</span>
          </div>
          <input id="modal_date_of_birth" name="date_of_birth" type="date" max="<?= date('Y-m-d') ?>">
        </div>
        <div class="field">
          <div class="field-label-row">
            <label for="modal_weight_kg" style="margin:0">Weight (kg)</label>
            <span class="label-optional">Optional</span>
          </div>
          <input id="modal_weight_kg" name="weight_kg" type="text" inputmode="decimal">
        </div>
      </div>

      <div class="field" style="margin-top:0.85rem">
        <div class="field-label-row">
          <label for="modal_color_markings" style="margin:0">Colour / markings</label>
          <span class="label-optional">Optional</span>
        </div>
        <input id="modal_color_markings" name="color_markings" type="text">
      </div>

      <div class="field">
        <div class="field-label-row">
          <label for="modal_notes" style="margin:0">Notes (temperament, allergies…)</label>
          <span class="label-optional">Optional</span>
        </div>
        <textarea id="modal_notes" name="notes" rows="3"></textarea>
      </div>

      <div class="row" style="margin-top:1.25rem; justify-content: space-between;">
        <button class="btn secondary" type="button" data-close-pet-edit>Cancel</button>
        <button class="btn" type="submit">Save</button>
      </div>
    </form>
  </div>
</div>

<script>
(function () {
  var modal = document.getElementById('pet-edit-modal');
  var form = document.getElementById('pet-edit-modal-form');
  if (!modal || !form) return;

  var preview = modal.querySelector('[data-modal-photo-preview]');
  var imgEl = modal.querySelector('[data-modal-photo-img]');
  var phEl = modal.querySelector('[data-modal-photo-placeholder]');
  var fileInput = modal.querySelector('[data-modal-photo-input]');
  var removeWrap = modal.querySelector('[data-modal-photo-remove-wrap]');
  var removeCheck = modal.querySelector('[data-modal-photo-remove]');
  var titleEl = document.getElementById('pet-edit-modal-title');
  var currentObjectUrl = null;
  var originalImageUrl = '';

  function setPhotoPreview(url) {
    if (url) {
      imgEl.src = url;
      imgEl.hidden = false;
      phEl.hidden = true;
      preview.classList.add('has-image');
    } else {
      imgEl.src = '';
      imgEl.hidden = true;
      phEl.hidden = false;
      preview.classList.remove('has-image');
    }
  }

  function openModal(pet) {
    if (currentObjectUrl) {
      URL.revokeObjectURL(currentObjectUrl);
      currentObjectUrl = null;
    }
    form.action = '/pets/' + pet.pet_id;
    titleEl.textContent = 'Edit ' + (pet.pet_name || 'pet');
    form.querySelector('#modal_pet_name').value = pet.pet_name || '';
    form.querySelector('#modal_species').value = pet.species || '';
    form.querySelector('#modal_breed').value = pet.breed || '';
    form.querySelector('#modal_sex').value = pet.sex || 'unknown';
    form.querySelector('#modal_date_of_birth').value = pet.date_of_birth || '';
    form.querySelector('#modal_weight_kg').value = pet.weight_kg || '';
    form.querySelector('#modal_color_markings').value = pet.color_markings || '';
    form.querySelector('#modal_notes').value = pet.notes || '';
    fileInput.value = '';
    removeCheck.checked = false;
    originalImageUrl = pet.image_url || '';
    removeWrap.hidden = !originalImageUrl;
    setPhotoPreview(originalImageUrl);

    modal.hidden = false;
    document.body.style.overflow = 'hidden';
    form.querySelector('#modal_pet_name').focus();
  }

  function closeModal() {
    modal.hidden = true;
    document.body.style.overflow = '';
  }

  document.querySelectorAll('[data-open-pet-edit]').forEach(function (btn) {
    btn.addEventListener('click', function (e) {
      e.preventDefault();
      e.stopPropagation();
      try {
        var pet = JSON.parse(btn.getAttribute('data-pet') || '{}');
        openModal(pet);
      } catch (err) {}
    });
  });

  modal.querySelectorAll('[data-close-pet-edit]').forEach(function (btn) {
    btn.addEventListener('click', closeModal);
  });

  modal.addEventListener('click', function (e) {
    if (e.target === modal) closeModal();
  });

  document.addEventListener('keydown', function (e) {
    if (e.key === 'Escape' && !modal.hidden) closeModal();
  });

  fileInput.addEventListener('change', function () {
    if (currentObjectUrl) {
      URL.revokeObjectURL(currentObjectUrl);
      currentObjectUrl = null;
    }
    var file = fileInput.files && fileInput.files[0];
    if (file) {
      removeCheck.checked = false;
      currentObjectUrl = URL.createObjectURL(file);
      setPhotoPreview(currentObjectUrl);
    } else {
      setPhotoPreview(removeCheck.checked ? '' : originalImageUrl);
    }
  });

  removeCheck.addEventListener('change', function () {
    if (removeCheck.checked) {
      fileInput.value = '';
      setPhotoPreview('');
    } else {
      setPhotoPreview(originalImageUrl);
    }
  });
})();
</script>
<?php endif; ?>
