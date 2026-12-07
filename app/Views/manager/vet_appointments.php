<?php
require __DIR__ . '/_nav.php';
$unitQuery = !empty($isSuper) ? '?unit_id=' . (int)$unitId : '';
?>

<div class="page-head">
  <div>
    <p class="eyebrow"><?= e($unitName) ?> Schedule Management</p>
    <h1>Veterinary Clinic Medical Appointments</h1>
    <p class="muted">7-day chronological weekly schedule for <?= e($unitName) ?>. Select any appointment block to inspect details, assign attending clinicians, and manage confirmed bookings.</p>
  </div>
</div>

<div id="manager-appointments-calendar" data-async-region="manager-appointments-calendar">
  <?php require __DIR__ . '/_vet_appointments_calendar.php'; ?>
</div>
