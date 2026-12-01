<?php
/** @var array $vet */
/** @var ?array $selectedPet */
/** @var ?array $linkedAppointment */
/** @var array $patients */
/** @var array $old */
/** @var array $errors */
use App\Core\CSRF;
use App\Services\VeterinarianClinicalService;

$val = static function (string $key, string $default = '') use ($old): string {
    return isset($old[$key]) && is_string($old[$key]) ? $old[$key] : $default;
};
$selectedPetId = (int)($old['pet_id'] ?? ($selectedPet['pet_id'] ?? 0));
$selectedPetLabel = $selectedPet
    ? ($selectedPet['pet_name'] . ' · ' . $selectedPet['species'] . (!empty($selectedPet['breed']) ? ' (' . $selectedPet['breed'] . ')' : '') . ' — ' . ($selectedPet['owner_name'] ?? ''))
    : '';
$consultDate = $val('consultation_date', $linkedAppointment['preferred_date'] ?? date('Y-m-d'));
$defaultWeight = $val('weight_kg', ($selectedPet && $selectedPet['weight_kg'] !== null) ? number_format((float)$selectedPet['weight_kg'], 2, '.', '') : '');
?>
<section class="vet-shell" data-vet-workspace>
  <div class="vet-breadcrumb" data-vet-stagger>
    <a href="/vetclinic/vet/medical-records">&larr; Back to Medical Records</a>
  </div>

  <header class="vet-page-head" data-vet-stagger>
    <div class="vet-page-head-main">
      <p class="vet-eyebrow">Veterinary Clinic · New Chart</p>
      <h1>Start Medical Record</h1>
      <p class="vet-subtitle">Select the patient, record initial physical measurements, and open the clinical chart.</p>
    </div>
  </header>

  <form method="post" action="/vetclinic/vet/medical-records" class="vet-chart-form" novalidate data-vet-form>
    <?= CSRF::field() ?>
    <?php if ($linkedAppointment): ?>
      <input type="hidden" name="appointment_id" value="<?= (int)$linkedAppointment['appointment_id'] ?>">
    <?php endif; ?>

    <!-- Section 1: Patient & Consultation -->
    <section class="vet-panel" data-vet-stagger>
      <div class="vet-panel-head">
        <div>
          <h2>1. Patient &amp; Consultation</h2>
          <p class="vet-panel-sub">Link this medical record to the patient and consultation date</p>
        </div>
        <?php if ($linkedAppointment): ?>
          <span class="vet-code tabular">Appointment #<?= (int)$linkedAppointment['appointment_id'] ?></span>
        <?php endif; ?>
      </div>

      <div class="vet-form-grid vet-form-grid-2">
        <div class="vet-field <?= !empty($errors['pet_id']) ? 'has-error' : '' ?>">
          <label for="vet-patient-combo-input">Patient <span class="vet-req" aria-hidden="true">*</span></label>
          <div class="vet-combobox" data-vet-combobox data-search-url="/vetclinic/vet/patients/search">
            <input type="hidden" name="pet_id" value="<?= $selectedPetId > 0 ? $selectedPetId : '' ?>" data-combo-value required>
            <input
              type="text"
              id="vet-patient-combo-input"
              class="vet-input"
              value="<?= e($selectedPetLabel) ?>"
              placeholder="Type patient name, species, or owner..."
              autocomplete="off"
              role="combobox"
              aria-expanded="false"
              aria-autocomplete="list"
              aria-controls="vet-patient-combo-list"
              data-combo-input
            >
            <div class="vet-combo-panel" id="vet-patient-combo-list" role="listbox" hidden data-combo-panel>
              <div class="vet-combo-skeleton" hidden data-combo-skeleton>
                <div class="vet-skel-line"></div>
                <div class="vet-skel-line is-short"></div>
                <div class="vet-skel-line"></div>
              </div>
              <div class="vet-combo-options" data-combo-options>
                <?php foreach ($patients as $pt):
                  $label = $pt['pet_name'] . ' · ' . $pt['species'] . (!empty($pt['breed']) ? ' (' . $pt['breed'] . ')' : '') . ' — ' . $pt['owner_name'];
                ?>
                  <button
                    type="button"
                    class="vet-combo-option <?= (int)$pt['pet_id'] === $selectedPetId ? 'is-selected' : '' ?>"
                    role="option"
                    data-combo-option
                    data-value="<?= (int)$pt['pet_id'] ?>"
                    data-label="<?= e($label) ?>"
                    data-weight="<?= $pt['weight_kg'] !== null ? e(number_format((float)$pt['weight_kg'], 2, '.', '')) : '' ?>"
                  >
                    <span class="vet-combo-opt-main"><?= e($pt['pet_name']) ?> <small><?= e($pt['species']) ?><?= !empty($pt['breed']) ? ' · ' . e($pt['breed']) : '' ?></small></span>
                    <span class="vet-combo-opt-sub">Owner: <?= e($pt['owner_name']) ?></span>
                  </button>
                <?php endforeach; ?>
              </div>
              <p class="vet-combo-empty" hidden data-combo-empty>No active patients match your search.</p>
            </div>
          </div>
          <?php if (!empty($errors['pet_id'])): ?>
            <p class="vet-field-error" role="alert"><?= e($errors['pet_id']) ?></p>
          <?php endif; ?>
        </div>

        <div class="vet-field">
          <label for="consultation_date">Consultation Date</label>
          <input type="date" id="consultation_date" name="consultation_date" class="vet-input" value="<?= e($consultDate) ?>" required>
        </div>
      </div>

      <div class="vet-field">
        <label for="chief_complaint">Chief Complaint / Reason for Visit</label>
        <input type="text" id="chief_complaint" name="chief_complaint" class="vet-input" maxlength="255"
               value="<?= e($val('chief_complaint')) ?>"
               placeholder="e.g., Annual wellness exam, 2-day lethargy & decreased appetite, pruritus...">
      </div>
    </section>

    <!-- Section 2: Initial Physical Measurements -->
    <section class="vet-panel" data-vet-stagger>
      <div class="vet-panel-head">
        <div>
          <h2>2. Physical Measurements</h2>
          <p class="vet-panel-sub">Record triage vitals now or add them anytime before finalizing</p>
        </div>
      </div>

      <div class="vet-form-grid vet-form-grid-4">
        <div class="vet-field <?= !empty($errors['weight_kg']) ? 'has-error' : '' ?>">
          <label for="weight_kg">Weight (kg)</label>
          <input type="number" id="weight_kg" name="weight_kg" step="0.01" min="0.05" max="250" class="vet-input tabular" value="<?= e($defaultWeight) ?>" placeholder="e.g. 12.40" data-weight-autofill>
          <?php if (!empty($errors['weight_kg'])): ?><p class="vet-field-error"><?= e($errors['weight_kg']) ?></p><?php endif; ?>
        </div>
        <div class="vet-field <?= !empty($errors['temperature_c']) ? 'has-error' : '' ?>">
          <label for="temperature_c">Temperature (°C)</label>
          <input type="number" id="temperature_c" name="temperature_c" step="0.1" min="32" max="44" class="vet-input tabular" value="<?= e($val('temperature_c')) ?>" placeholder="38.5">
          <?php if (!empty($errors['temperature_c'])): ?><p class="vet-field-error"><?= e($errors['temperature_c']) ?></p><?php endif; ?>
        </div>
        <div class="vet-field <?= !empty($errors['heart_rate_bpm']) ? 'has-error' : '' ?>">
          <label for="heart_rate_bpm">Heart Rate (bpm)</label>
          <input type="number" id="heart_rate_bpm" name="heart_rate_bpm" min="20" max="350" class="vet-input tabular" value="<?= e($val('heart_rate_bpm')) ?>" placeholder="110">
          <?php if (!empty($errors['heart_rate_bpm'])): ?><p class="vet-field-error"><?= e($errors['heart_rate_bpm']) ?></p><?php endif; ?>
        </div>
        <div class="vet-field <?= !empty($errors['respiratory_rate_rpm']) ? 'has-error' : '' ?>">
          <label for="respiratory_rate_rpm">Resp. Rate (rpm)</label>
          <input type="number" id="respiratory_rate_rpm" name="respiratory_rate_rpm" min="4" max="180" class="vet-input tabular" value="<?= e($val('respiratory_rate_rpm')) ?>" placeholder="24">
          <?php if (!empty($errors['respiratory_rate_rpm'])): ?><p class="vet-field-error"><?= e($errors['respiratory_rate_rpm']) ?></p><?php endif; ?>
        </div>
      </div>

      <div class="vet-form-grid vet-form-grid-3">
        <div class="vet-field">
          <label for="hydration_status">Hydration</label>
          <select id="hydration_status" name="hydration_status" class="vet-select">
            <option value="">Select hydration status...</option>
            <?php foreach (VeterinarianClinicalService::HYDRATION_OPTIONS as $opt): ?>
              <option value="<?= e($opt) ?>" <?= $val('hydration_status') === $opt ? 'selected' : '' ?>><?= e($opt) ?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="vet-field">
          <label for="crt_seconds">Capillary Refill Time (CRT)</label>
          <select id="crt_seconds" name="crt_seconds" class="vet-select">
            <option value="">Select CRT...</option>
            <?php foreach (VeterinarianClinicalService::CRT_OPTIONS as $opt): ?>
              <option value="<?= e($opt) ?>" <?= $val('crt_seconds') === $opt ? 'selected' : '' ?>><?= e($opt) ?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="vet-field">
          <label for="mucous_membranes">Mucous Membranes</label>
          <select id="mucous_membranes" name="mucous_membranes" class="vet-select">
            <option value="">Select appearance...</option>
            <?php foreach (VeterinarianClinicalService::MUCOUS_MEMBRANE_OPTIONS as $opt): ?>
              <option value="<?= e($opt) ?>" <?= $val('mucous_membranes') === $opt ? 'selected' : '' ?>><?= e($opt) ?></option>
            <?php endforeach; ?>
          </select>
        </div>
      </div>
    </section>

    <!-- Section 3: Initial SOAP Notes -->
    <section class="vet-panel" data-vet-stagger>
      <div class="vet-panel-head">
        <div>
          <h2>3. Initial SOAP Assessment</h2>
          <p class="vet-panel-sub">You will be able to order diagnostics, log treatments, issue prescriptions, and finalize after creating the chart</p>
        </div>
      </div>

      <div class="vet-soap-grid">
        <div class="vet-field">
          <label for="soap_subjective"><span class="vet-soap-letter">S</span> Subjective (History &amp; Owner Report)</label>
          <textarea id="soap_subjective" name="soap_subjective" rows="3" class="vet-textarea" placeholder="Symptoms, duration, appetite, activity, prior medications..."><?= e($val('soap_subjective')) ?></textarea>
        </div>
        <div class="vet-field">
          <label for="soap_objective"><span class="vet-soap-letter">O</span> Objective (Physical Exam Findings)</label>
          <textarea id="soap_objective" name="soap_objective" rows="3" class="vet-textarea" placeholder="Auscultation, palpation, coat/skin, eyes/ears/oral cavity findings..."><?= e($val('soap_objective')) ?></textarea>
        </div>
        <div class="vet-field">
          <label for="soap_assessment"><span class="vet-soap-letter">A</span> Assessment (Working Diagnosis / Differentials)</label>
          <textarea id="soap_assessment" name="soap_assessment" rows="3" class="vet-textarea" placeholder="Primary clinical impression and rule-outs..."><?= e($val('soap_assessment')) ?></textarea>
        </div>
        <div class="vet-field">
          <label for="soap_plan"><span class="vet-soap-letter">P</span> Plan (Diagnostics, Therapeutics &amp; Follow-up)</label>
          <textarea id="soap_plan" name="soap_plan" rows="3" class="vet-textarea" placeholder="Recommended lab work, treatment plan, owner home care, recheck timeline..."><?= e($val('soap_plan')) ?></textarea>
        </div>
      </div>

      <div class="vet-form-footer">
        <a href="/vetclinic/vet/medical-records" class="vet-btn vet-btn-ghost">Cancel</a>
        <div class="vet-form-footer-right">
          <button type="submit" name="record_status" value="IN_PROGRESS" class="vet-btn vet-btn-primary" data-vet-submit>
            Create Clinical Chart
          </button>
        </div>
      </div>
    </section>
  </form>
</section>
