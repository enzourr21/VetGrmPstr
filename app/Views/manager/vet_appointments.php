<?php
require __DIR__ . '/_nav.php';
$unitQuery = !empty($isSuper) ? '?unit_id=' . (int)$unitId : '';
?>

<div class="page-head">
  <div>
    <h1>Veterinary Clinic Medical Appointments</h1>
  </div>
</div>

<div id="manager-appointments-calendar" data-async-region="manager-appointments-calendar">
  <?php require __DIR__ . '/_vet_appointments_calendar.php'; ?>
</div>
