<?php
/** @var array $staff */
$currentPath = parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH) ?: '';
?>
<link rel="stylesheet" href="/assets/css/vetclinic_clinical.css">
<nav class="vc-subnav" aria-label="Veterinary Clinic Clinical Workflow">
  <div class="vc-subnav-links">
    <?php if (!empty($staff['is_recep']) || !empty($staff['is_nurse']) || !empty($staff['is_vet'])): ?>
      <a href="/vet/clinical/check-in" class="vc-subnav-link <?= str_starts_with($currentPath, '/vet/clinical/check-in') ? 'is-active' : '' ?>">Check-In &amp; Revisit</a>
      <a href="/vet/clinical/pending-followup" class="vc-subnav-link <?= str_starts_with($currentPath, '/vet/clinical/pending-followup') ? 'is-active' : '' ?>">Pending Follow-Up</a>
    <?php endif; ?>
    <?php if (!empty($staff['is_bm'])): ?>
      <a href="/vet/clinical/settings" class="vc-subnav-link <?= str_starts_with($currentPath, '/vet/clinical/settings') ? 'is-active' : '' ?>">Clinic Settings</a>
    <?php endif; ?>
    <?php if (!empty($staff['is_vet'])): ?>
      <a href="/vetclinic/vet/overview" class="vc-subnav-link">Vet Workspace</a>
    <?php elseif (!empty($staff['is_recep'])): ?>
      <a href="/vetclinic/receptionist/overview" class="vc-subnav-link">Receptionist Desk</a>
    <?php elseif (!empty($staff['is_bm'])): ?>
      <a href="/manager/units/2/settings" class="vc-subnav-link">Manager Settings</a>
    <?php endif; ?>
  </div>
  <div class="vc-subnav-actor">
    <strong><?= e($staff['staff_name']) ?></strong>
    <span class="vc-muted">· <?= e($staff['position']) ?></span>
  </div>
</nav>
