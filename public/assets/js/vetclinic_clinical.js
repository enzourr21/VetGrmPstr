/**
 * PawCariño Veterinary Clinic — Stage 2 Progressive Enhancement JS
 * - Per-vital omission UX in Section 01: dynamically shows/requires *_omitted_reason
 *   whenever a core vital input is blank and the user clicks "Complete Intake & Queue for Vet".
 */
(function () {
  'use strict';

  var intakeForm = document.querySelector('[data-vc-intake-form]');
  if (!intakeForm) return;

  var vitalPairs = [
    { vital: 'weight_kg', reason: 'weight_omitted_reason' },
    { vital: 'temperature_c', reason: 'temperature_omitted_reason' },
    { vital: 'heart_rate_bpm', reason: 'heart_rate_omitted_reason' },
    { vital: 'respiratory_rate_rpm', reason: 'respiratory_rate_omitted_reason' }
  ];

  function syncOmissionFields(requireBlankReasons) {
    vitalPairs.forEach(function (pair) {
      var vitalEl = intakeForm.querySelector('[name="' + pair.vital + '"]');
      var reasonEl = intakeForm.querySelector('[name="' + pair.reason + '"]');
      var wrapEl = intakeForm.querySelector('[data-omitted-wrap="' + pair.reason + '"]');
      if (!vitalEl || !reasonEl || !wrapEl) return;

      var isBlank = String(vitalEl.value || '').trim() === '';
      wrapEl.hidden = !isBlank;
      reasonEl.required = Boolean(requireBlankReasons && isBlank);
    });
  }

  vitalPairs.forEach(function (pair) {
    var vitalEl = intakeForm.querySelector('[name="' + pair.vital + '"]');
    if (vitalEl) {
      vitalEl.addEventListener('input', function () {
        syncOmissionFields(false);
      });
    }
  });

  intakeForm.querySelectorAll('button[data-intake-submit-status]').forEach(function (btn) {
    btn.addEventListener('click', function () {
      var status = btn.getAttribute('data-intake-submit-status') || 'DRAFT';
      var statusInput = intakeForm.querySelector('input[name="intake_status"]');
      if (statusInput) {
        statusInput.value = status;
      }
      syncOmissionFields(status === 'COMPLETED');
    });
  });

  syncOmissionFields(false);
})();
