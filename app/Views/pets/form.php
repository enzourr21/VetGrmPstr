<?php
$existingImage = trim((string)($pet['image_url'] ?? ''));
?>
<a class="breadcrumb-link" href="/pets"><span class="arrow-back" aria-hidden="true">&larr;</span> My pets</a>
<div class="page-header">
  <div>
    <h1><?= e($title) ?></h1>
    <p class="muted">Keep your pet's photo, species, breed, weight, and care notes accurate for our clinical and grooming teams.</p>
  </div>
</div>

<form method="post" action="<?= e($action) ?>" enctype="multipart/form-data" class="card" data-pet-form>
  <?= \App\Core\CSRF::field() ?>

  <div class="pet-photo-field">
    <div class="pet-photo-preview <?= $existingImage !== '' ? 'has-image' : '' ?>" data-pet-photo-preview>
      <img
        src="<?= e($existingImage !== '' ? $existingImage : '') ?>"
        alt="<?= e($pet['pet_name'] ?? 'Pet photo preview') ?>"
        data-pet-photo-img
        <?= $existingImage !== '' ? '' : 'hidden' ?>
      >
      <span class="pet-photo-placeholder" data-pet-photo-placeholder <?= $existingImage !== '' ? 'hidden' : '' ?> aria-hidden="true">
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
        <label for="pet_image" style="margin:0">Pet photo</label>
        <span class="label-optional">Optional</span>
      </div>
      <input
        id="pet_image"
        name="pet_image"
        type="file"
        accept="image/jpeg,image/png,image/webp,image/gif"
        class="pet-photo-input"
        data-pet-photo-input
      >
      <p class="caption" style="margin: 0.3rem 0 0;">JPG, PNG, WebP, or GIF &middot; Max 5 MB</p>
      <?php if ($existingImage !== ''): ?>
        <label class="pet-photo-remove-label">
          <input type="checkbox" name="remove_image" value="1" data-pet-photo-remove>
          <span>Remove current photo</span>
        </label>
      <?php endif; ?>
      <?php if (isset($errors['pet_image'])): ?><div class="field-error"><?= e($errors['pet_image']) ?></div><?php endif; ?>
    </div>
  </div>

  <div class="form-grid-3">
    <div class="field">
      <div class="field-label-row">
        <label for="pet_name" style="margin:0">Pet name</label>
      </div>
      <input id="pet_name" name="pet_name" type="text" required value="<?= e($pet['pet_name'] ?? '') ?>">
      <?php if (isset($errors['pet_name'])): ?><div class="field-error"><?= e($errors['pet_name']) ?></div><?php endif; ?>
    </div>
    <div class="field">
      <div class="field-label-row">
        <label for="species" style="margin:0">Species</label>
      </div>
      <select id="species" name="species" required>
        <option value="">Choose…</option>
        <?php foreach (\App\Controllers\PetController::SPECIES as $s): ?><option <?= ($pet['species'] ?? '') === $s ? 'selected' : '' ?>><?= e($s) ?></option><?php endforeach; ?>
      </select>
      <?php if (isset($errors['species'])): ?><div class="field-error"><?= e($errors['species']) ?></div><?php endif; ?>
    </div>
    <div class="field">
      <div class="field-label-row">
        <label for="breed" style="margin:0">Breed</label>
        <span class="label-optional">Optional</span>
      </div>
      <input id="breed" name="breed" type="text" value="<?= e($pet['breed'] ?? '') ?>">
    </div>
  </div>

  <div class="form-grid-3" style="margin-top:0.85rem">
    <div class="field">
      <div class="field-label-row">
        <label for="sex" style="margin:0">Sex</label>
      </div>
      <select id="sex" name="sex">
        <?php foreach (['unknown','male','female'] as $s): ?><option value="<?= $s ?>" <?= ($pet['sex'] ?? 'unknown') === $s ? 'selected' : '' ?>><?= ucfirst($s) ?></option><?php endforeach; ?>
      </select>
    </div>
    <div class="field">
      <div class="field-label-row">
        <label for="date_of_birth" style="margin:0">Date of birth</label>
        <span class="label-optional">Optional</span>
      </div>
      <input id="date_of_birth" name="date_of_birth" type="date" max="<?= date('Y-m-d') ?>" value="<?= e($pet['date_of_birth'] ?? '') ?>">
      <?php if (isset($errors['date_of_birth'])): ?><div class="field-error"><?= e($errors['date_of_birth']) ?></div><?php endif; ?>
    </div>
    <div class="field">
      <div class="field-label-row">
        <label for="weight_kg" style="margin:0">Weight (kg)</label>
        <span class="label-optional">Optional</span>
      </div>
      <input id="weight_kg" name="weight_kg" type="text" inputmode="decimal" value="<?= e($pet['weight_kg'] ?? '') ?>">
      <?php if (isset($errors['weight_kg'])): ?><div class="field-error"><?= e($errors['weight_kg']) ?></div><?php endif; ?>
    </div>
  </div>

  <div class="field" style="margin-top:0.85rem">
    <div class="field-label-row">
      <label for="color_markings" style="margin:0">Colour / markings</label>
      <span class="label-optional">Optional</span>
    </div>
    <input id="color_markings" name="color_markings" type="text" value="<?= e($pet['color_markings'] ?? '') ?>">
  </div>

  <div class="field">
    <div class="field-label-row">
      <label for="notes" style="margin:0">Notes (temperament, allergies…)</label>
      <span class="label-optional">Optional</span>
    </div>
    <textarea id="notes" name="notes" rows="3"><?= e($pet['notes'] ?? '') ?></textarea>
  </div>

  <div class="row" style="margin-top:1.25rem; justify-content: space-between;">
    <a class="btn secondary" href="/pets">Cancel</a>
    <button class="btn" type="submit">Save</button>
  </div>
</form>
