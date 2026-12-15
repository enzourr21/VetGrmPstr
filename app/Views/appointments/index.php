<?php
$activeTab = (($activeTab ?? 'clinic') === 'grooming') ? 'grooming' : 'clinic';
$newHref = $activeTab === 'grooming' ? '/appointments/new?type=grooming' : '/appointments/new?type=medical';
?>
<div class="page-header">
  <div>
    <h1>My Appointments</h1>
  </div>
  <a class="btn" href="<?= e($newHref) ?>">New request</a>
</div>

<div id="customer-appointments-results" data-async-region="customer-appointments-results">
  <?php require APP_ROOT . '/app/Views/appointments/_list_results.php'; ?>
</div>

<dialog class="modal modal-detail-sheet" id="customer-detail-modal" aria-labelledby="customer-detail-modal-title">
  <div class="modal-head">
    <h3 id="customer-detail-modal-title" data-detail-modal-title-el>Details</h3>
    <button type="button" class="btn ghost btn-sm" data-modal-close aria-label="Close details">&times;</button>
  </div>
  <div class="modal-body" data-detail-modal-body></div>
</dialog>
