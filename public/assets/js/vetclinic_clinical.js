/**
 * PawCariño Veterinary Clinic — Staff Consultation Progressive Enhancement JS
 * 1. Collapsible gated section accordions (all 6 sections collapsed by default).
 * 2. Section 01 on-demand omission-reason confirmation modal.
 * 3. Section 05 dynamic multi-test order builder with conditional external referral fields.
 */
(function () {
  'use strict';

  // ---------------------------------------------------------------------------
  // 0. One-Time Open-Section & Scroll Position Persistence Across Form Submits
  // ---------------------------------------------------------------------------
  var consultRoot = document.querySelector('[data-vc-consultation]');
  var stateStorageKey = consultRoot
    ? 'vc_consult_state:' + window.location.pathname + window.location.search
    : null;

  function saveConsultationViewState(source) {
    if (!consultRoot || !stateStorageKey) return;
    try {
      var openSections = [];
      consultRoot.querySelectorAll('[data-vc-sec-acc].is-open').forEach(function (card) {
        if (card.id) {
          openSections.push(card.id);
        }
      });

      var extraSectionId = null;
      if (typeof source === 'string' && source !== '') {
        extraSectionId = source;
      } else if (source && typeof source.closest === 'function') {
        var parentSec = source.closest('[data-vc-sec-acc]');
        if (parentSec && parentSec.id) {
          extraSectionId = parentSec.id;
        } else if (source.closest('[data-vc-rx-modal]')) {
          extraSectionId = 'section-06';
        }
      }
      if (extraSectionId && openSections.indexOf(extraSectionId) === -1) {
        openSections.push(extraSectionId);
      }

      sessionStorage.setItem(stateStorageKey, JSON.stringify({
        openSections: openSections,
        scrollY: window.scrollY || window.pageYOffset || 0,
        ts: Date.now()
      }));
    } catch (e) {}
  }

  function restoreConsultationViewState() {
    if (!consultRoot || !stateStorageKey) return;
    var raw = null;
    try {
      raw = sessionStorage.getItem(stateStorageKey);
      if (raw !== null) {
        sessionStorage.removeItem(stateStorageKey);
      }
    } catch (e) {
      return;
    }
    if (!raw) return;

    var state = null;
    try {
      state = JSON.parse(raw);
    } catch (e) {
      return;
    }
    if (!state || typeof state !== 'object') return;
    if (typeof state.ts !== 'number' || (Date.now() - state.ts) > 15000) return;

    var openList = Array.isArray(state.openSections) ? state.openSections : [];
    var savedScrollY = typeof state.scrollY === 'number' && state.scrollY >= 0 ? state.scrollY : 0;

    consultRoot.classList.add('vc-no-transition');

    openList.forEach(function (secId) {
      if (typeof secId !== 'string' || !secId) return;
      var card = document.getElementById(secId);
      if (!card || !card.hasAttribute('data-vc-sec-acc')) return;
      if (card.getAttribute('data-locked') === '1') return;
      var trigger = card.querySelector('[data-vc-sec-trigger]');
      var panel = card.querySelector('.vc-sec-acc-panel');
      if (!trigger || trigger.disabled || !panel) return;
      card.classList.add('is-open');
      trigger.setAttribute('aria-expanded', 'true');
      panel.setAttribute('aria-hidden', 'false');
    });

    if (window.location.hash && window.history && typeof window.history.replaceState === 'function') {
      try {
        window.history.replaceState(null, '', window.location.pathname + window.location.search);
      } catch (e) {}
    }

    var applyScroll = function () {
      try {
        window.scrollTo({ top: savedScrollY, behavior: 'instant' });
      } catch (e) {
        window.scrollTo(0, savedScrollY);
      }
    };

    window.requestAnimationFrame(function () {
      applyScroll();
      window.requestAnimationFrame(function () {
        applyScroll();
        consultRoot.classList.remove('vc-no-transition');
      });
    });
  }

  restoreConsultationViewState();

  if (consultRoot) {
    consultRoot.addEventListener('submit', function (ev) {
      if (ev.defaultPrevented) return;
      var form = ev.target;
      if (!form || form.tagName !== 'FORM') return;
      saveConsultationViewState(form);
    });
  }

  // ---------------------------------------------------------------------------
  // 1. Collapsible Staff Section Accordions (Collapsed by Default)
  // ---------------------------------------------------------------------------
  document.querySelectorAll('[data-vc-sec-acc]').forEach(function (card) {
    var trigger = card.querySelector('[data-vc-sec-trigger]');
    var panel = card.querySelector('.vc-sec-acc-panel');
    if (!trigger || !panel) return;

    trigger.addEventListener('click', function () {
      if (card.getAttribute('data-locked') === '1' || trigger.disabled) {
        return;
      }
      var isOpen = card.classList.toggle('is-open');
      trigger.setAttribute('aria-expanded', isOpen ? 'true' : 'false');
      panel.setAttribute('aria-hidden', isOpen ? 'false' : 'true');
    });
  });

  // ---------------------------------------------------------------------------
  // 2. Section 01 On-Demand Omission-Reason Modal
  // ---------------------------------------------------------------------------
  var intakeForm = document.querySelector('[data-vc-intake-form]');
  if (intakeForm) {
    var modal = document.querySelector('[data-vc-omission-modal]');
    var fieldsHost = modal ? modal.querySelector('[data-vc-omission-fields]') : null;
    var errorBox = modal ? modal.querySelector('[data-vc-omission-error]') : null;
    var confirmBtn = modal ? modal.querySelector('[data-vc-omission-confirm]') : null;
    var closeBtns = modal ? modal.querySelectorAll('[data-vc-omission-close]') : [];
    var lastTriggerBtn = null;

    var vitalPairs = [
      { vital: 'weight_kg', reason: 'weight_omitted_reason', label: 'Weight (kg)', placeholder: 'e.g. Patient too fractious for scale' },
      { vital: 'temperature_c', reason: 'temperature_omitted_reason', label: 'Temperature (°C)', placeholder: 'e.g. Deferred until vet sedation' },
      { vital: 'heart_rate_bpm', reason: 'heart_rate_omitted_reason', label: 'Heart Rate (bpm)', placeholder: 'e.g. Excessive panting / vocalization' },
      { vital: 'respiratory_rate_rpm', reason: 'respiratory_rate_omitted_reason', label: 'Respiratory Rate (rpm)', placeholder: 'e.g. Patient continuously panting' }
    ];

    function getMissingVitals() {
      var missing = [];
      vitalPairs.forEach(function (pair) {
        var vitalEl = intakeForm.querySelector('[name="' + pair.vital + '"]');
        if (!vitalEl) return;
        if (String(vitalEl.value || '').trim() === '') {
          missing.push(pair);
        }
      });
      return missing;
    }

    function clearNonOmittedReasons() {
      vitalPairs.forEach(function (pair) {
        var vitalEl = intakeForm.querySelector('[name="' + pair.vital + '"]');
        var reasonEl = intakeForm.querySelector('[name="' + pair.reason + '"]');
        if (vitalEl && reasonEl && String(vitalEl.value || '').trim() !== '') {
          reasonEl.value = '';
        }
      });
    }

    function hideError() {
      if (errorBox) {
        errorBox.hidden = true;
        errorBox.textContent = '';
      }
    }

    function showError(msg) {
      if (errorBox) {
        errorBox.textContent = msg;
        errorBox.hidden = false;
      }
    }

    function closeModal() {
      if (!modal || modal.hidden) return;
      modal.hidden = true;
      hideError();
      if (lastTriggerBtn && typeof lastTriggerBtn.focus === 'function') {
        lastTriggerBtn.focus();
      }
    }

    function openModal(missingVitals) {
      if (!modal || !fieldsHost) return;
      hideError();
      fieldsHost.textContent = '';

      var firstInput = null;
      missingVitals.forEach(function (pair) {
        var hiddenReason = intakeForm.querySelector('[name="' + pair.reason + '"]');
        var existingVal = hiddenReason ? String(hiddenReason.value || '') : '';

        var wrap = document.createElement('div');
        wrap.className = 'vc-field';

        var lbl = document.createElement('label');
        lbl.setAttribute('for', 'vc-modal-' + pair.reason);
        lbl.textContent = 'Reason ' + pair.label + ' was omitted *';

        var inp = document.createElement('input');
        inp.id = 'vc-modal-' + pair.reason;
        inp.type = 'text';
        inp.maxLength = 255;
        inp.required = true;
        inp.value = existingVal;
        inp.placeholder = pair.placeholder;
        inp.setAttribute('data-omission-target', pair.reason);
        inp.addEventListener('keydown', function (ev) {
          if (ev.key === 'Enter') {
            ev.preventDefault();
            confirmAndSubmit();
          }
        });

        wrap.appendChild(lbl);
        wrap.appendChild(inp);
        fieldsHost.appendChild(wrap);
        if (!firstInput) {
          firstInput = inp;
        }
      });

      modal.hidden = false;
      if (firstInput) {
        firstInput.focus();
      }
    }

    function confirmAndSubmit() {
      if (!fieldsHost) return;
      hideError();

      var modalInputs = fieldsHost.querySelectorAll('input[data-omission-target]');
      var firstEmpty = null;
      modalInputs.forEach(function (inp) {
        if (String(inp.value || '').trim() === '' && !firstEmpty) {
          firstEmpty = inp;
        }
      });

      if (firstEmpty) {
        showError('Please enter a reason for every omitted vital measurement before completing intake.');
        firstEmpty.focus();
        return;
      }

      clearNonOmittedReasons();
      modalInputs.forEach(function (inp) {
        var targetName = inp.getAttribute('data-omission-target');
        var hiddenReason = intakeForm.querySelector('[name="' + targetName + '"]');
        if (hiddenReason) {
          hiddenReason.value = String(inp.value || '').trim();
        }
      });

      var statusInput = intakeForm.querySelector('input[name="intake_status"]');
      if (statusInput) {
        statusInput.value = 'COMPLETED';
      }

      if (modal) {
        modal.hidden = true;
      }
      saveConsultationViewState(intakeForm);
      intakeForm.submit();
    }

    intakeForm.querySelectorAll('button[data-intake-submit-status]').forEach(function (btn) {
      btn.addEventListener('click', function (ev) {
        var status = btn.getAttribute('data-intake-submit-status') || 'COMPLETED';
        var statusInput = intakeForm.querySelector('input[name="intake_status"]');
        if (statusInput) {
          statusInput.value = status;
        }

        if (status !== 'COMPLETED') {
          return;
        }

        clearNonOmittedReasons();
        var missing = getMissingVitals();
        if (missing.length === 0) {
          return;
        }

        ev.preventDefault();
        lastTriggerBtn = btn;
        openModal(missing);
      });
    });

    if (confirmBtn) {
      confirmBtn.addEventListener('click', confirmAndSubmit);
    }

    closeBtns.forEach(function (btn) {
      btn.addEventListener('click', closeModal);
    });

    if (modal) {
      modal.addEventListener('click', function (ev) {
        if (ev.target === modal) {
          closeModal();
        }
      });
    }

    document.addEventListener('keydown', function (ev) {
      if (ev.key === 'Escape' && modal && !modal.hidden) {
        ev.preventDefault();
        closeModal();
      }
    });
  }

  // ---------------------------------------------------------------------------
  // 3. Section 05 Dynamic Multi-Test Order Builder
  // ---------------------------------------------------------------------------
  var diagBuilder = document.querySelector('[data-vc-diag-builder]');
  if (diagBuilder) {
    var rowsHost = diagBuilder.querySelector('[data-vc-diag-rows]');
    var addBtn = diagBuilder.querySelector('[data-vc-diag-add]');

    function syncReferralVisibility(row) {
      var locSelect = row.querySelector('[data-vc-diag-location]');
      var refBox = row.querySelector('[data-vc-diag-referral-fields]');
      if (!locSelect || !refBox) return;
      var isExternal = locSelect.value === 'EXTERNAL_REFERRAL';
      refBox.hidden = !isExternal;
      if (!isExternal) {
        refBox.querySelectorAll('input').forEach(function (inp) {
          inp.value = '';
        });
      }
    }

    function reindexDiagRows() {
      if (!rowsHost) return;
      var rows = rowsHost.querySelectorAll('[data-vc-diag-row]');
      var showRemove = rows.length > 1;
      rows.forEach(function (row, idx) {
        var lbl = row.querySelector('[data-vc-diag-row-label]');
        if (lbl) {
          lbl.textContent = 'Test #' + (idx + 1);
        }
        var rmBtn = row.querySelector('[data-vc-diag-remove]');
        if (rmBtn) {
          rmBtn.hidden = !showRemove;
        }
        row.querySelectorAll('[name]').forEach(function (field) {
          var currentName = field.getAttribute('name') || '';
          var updatedName = currentName.replace(/^tests\[\d+\]/, 'tests[' + idx + ']');
          field.setAttribute('name', updatedName);
        });
      });
    }

    function bindDiagRow(row) {
      var locSelect = row.querySelector('[data-vc-diag-location]');
      if (locSelect) {
        locSelect.addEventListener('change', function () {
          syncReferralVisibility(row);
        });
      }
      var rmBtn = row.querySelector('[data-vc-diag-remove]');
      if (rmBtn) {
        rmBtn.addEventListener('click', function () {
          if (!rowsHost) return;
          var rows = rowsHost.querySelectorAll('[data-vc-diag-row]');
          if (rows.length <= 1) return;
          row.remove();
          reindexDiagRows();
        });
      }
      syncReferralVisibility(row);
    }

    if (rowsHost) {
      rowsHost.querySelectorAll('[data-vc-diag-row]').forEach(bindDiagRow);
      reindexDiagRows();
    }

    if (addBtn && rowsHost) {
      addBtn.addEventListener('click', function () {
        var firstRow = rowsHost.querySelector('[data-vc-diag-row]');
        if (!firstRow) return;
        var clone = firstRow.cloneNode(true);
        clone.querySelectorAll('input').forEach(function (inp) {
          inp.value = '';
        });
        clone.querySelectorAll('select').forEach(function (sel) {
          sel.selectedIndex = 0;
        });
        rowsHost.appendChild(clone);
        bindDiagRow(clone);
        reindexDiagRows();
        var nameInput = clone.querySelector('input[type="text"]');
        if (nameInput) {
          nameInput.focus();
        }
      });
    }
  }

  // ---------------------------------------------------------------------------
  // 4. Section 04 Dynamic Multi-Treatment Batch Builder
  // ---------------------------------------------------------------------------
  var treatBuilder = document.querySelector('[data-vc-treat-builder]');
  if (treatBuilder) {
    var treatHost = treatBuilder.querySelector('[data-vc-treat-rows]');
    var treatAddBtn = treatBuilder.querySelector('[data-vc-treat-add]');

    function reindexTreatRows() {
      if (!treatHost) return;
      var rows = treatHost.querySelectorAll('[data-vc-treat-row]');
      var showRemove = rows.length > 1;
      rows.forEach(function (row, idx) {
        var lbl = row.querySelector('[data-vc-treat-row-label]');
        if (lbl) {
          lbl.textContent = 'Treatment #' + (idx + 1);
        }
        var rmBtn = row.querySelector('[data-vc-treat-remove]');
        if (rmBtn) {
          rmBtn.hidden = !showRemove;
        }
        row.querySelectorAll('[name]').forEach(function (field) {
          var currentName = field.getAttribute('name') || '';
          var updatedName = currentName.replace(/^treatments\[\d+\]/, 'treatments[' + idx + ']');
          field.setAttribute('name', updatedName);
        });
      });
    }

    function bindTreatRow(row) {
      var rmBtn = row.querySelector('[data-vc-treat-remove]');
      if (rmBtn) {
        rmBtn.addEventListener('click', function () {
          if (!treatHost) return;
          var rows = treatHost.querySelectorAll('[data-vc-treat-row]');
          if (rows.length <= 1) return;
          row.remove();
          reindexTreatRows();
        });
      }
    }

    if (treatHost) {
      treatHost.querySelectorAll('[data-vc-treat-row]').forEach(bindTreatRow);
      reindexTreatRows();
    }

    if (treatAddBtn && treatHost) {
      treatAddBtn.addEventListener('click', function () {
        var firstRow = treatHost.querySelector('[data-vc-treat-row]');
        if (!firstRow) return;
        var clone = firstRow.cloneNode(true);
        clone.querySelectorAll('input').forEach(function (inp) {
          if (inp.type === 'checkbox') {
            inp.checked = false;
          } else {
            inp.value = '';
          }
        });
        clone.querySelectorAll('select').forEach(function (sel) {
          sel.selectedIndex = 0;
        });
        treatHost.appendChild(clone);
        bindTreatRow(clone);
        reindexTreatRows();
        var nameInput = clone.querySelector('input[type="text"]');
        if (nameInput) {
          nameInput.focus();
        }
      });
    }
  }

  // ---------------------------------------------------------------------------
  // 5. Section 06 Medication Modal (Add / View / Edit / Delete + Route Auto-Map)
  // ---------------------------------------------------------------------------
  var rxModal = document.querySelector('[data-vc-rx-modal]');
  if (rxModal) {
    var recordId = rxModal.getAttribute('data-record-id') || '';
    var canEdit = rxModal.getAttribute('data-can-edit') === '1';
    var rxForm = rxModal.querySelector('[data-vc-rx-form]');
    var rxDeleteForm = rxModal.querySelector('[data-vc-rx-delete-form]');
    var rxTitle = rxModal.querySelector('[data-vc-rx-modal-title]');
    var rxSubtitle = rxModal.querySelector('[data-vc-rx-modal-subtitle]');
    var rxSubmitBtn = rxModal.querySelector('[data-vc-rx-submit]');
    var rxDeleteBtn = rxModal.querySelector('[data-vc-rx-delete]');
    var rxCloseBtns = rxModal.querySelectorAll('[data-vc-rx-close]');
    var rxTypeSelect = rxModal.querySelector('[data-vc-rx-type]');
    var rxRouteInput = rxModal.querySelector('#vc-rx-route');
    var rxNameInput = rxModal.querySelector('#vc-rx-medication-name');
    var rxQtyInput = rxModal.querySelector('#vc-rx-quantity');
    var rxDosageInput = rxModal.querySelector('#vc-rx-dosage');
    var rxFreqInput = rxModal.querySelector('#vc-rx-frequency');
    var rxDurInput = rxModal.querySelector('#vc-rx-duration');
    var rxInstInput = rxModal.querySelector('#vc-rx-instructions');
    var rxPickupInput = rxModal.querySelector('#vc-rx-pickup-only');
    var lastRxTrigger = null;

    var medTypeRouteMap = {
      'Tablet / Pill': 'Oral (PO)',
      'Capsule': 'Oral (PO)',
      'Chewable': 'Oral (PO)',
      'Oral Liquid / Syrup': 'Oral (PO)',
      'Ointment / Cream': 'Topical',
      'Spot-On / Shampoo': 'Topical',
      'Eye Drops': 'Ophthalmic',
      'Ear Drops': 'Otic',
      'Injection': 'Subcutaneous (SC)'
    };

    if (rxTypeSelect && rxRouteInput) {
      rxTypeSelect.addEventListener('change', function () {
        var mapped = medTypeRouteMap[rxTypeSelect.value];
        if (mapped) {
          rxRouteInput.value = mapped;
        }
      });
    }

    function setRxFieldsDisabled(disabled) {
      if (!rxForm) return;
      rxForm.querySelectorAll('input, select, textarea').forEach(function (el) {
        if (el.type === 'hidden') return;
        el.disabled = disabled;
      });
    }

    function closeRxModal() {
      if (rxModal.hidden) return;
      rxModal.hidden = true;
      if (lastRxTrigger && typeof lastRxTrigger.focus === 'function') {
        lastRxTrigger.focus();
      }
    }

    function openAddRxModal(triggerEl) {
      if (!canEdit || !rxForm) return;
      lastRxTrigger = triggerEl || null;
      rxForm.action = '/vet/clinical/consultations/' + recordId + '/prescriptions';
      if (rxTitle) rxTitle.textContent = 'Add Medication';
      if (rxSubtitle) rxSubtitle.textContent = 'Enter prescription details to add a take-home medication.';
      if (rxNameInput) rxNameInput.value = '';
      if (rxQtyInput) rxQtyInput.value = '';
      if (rxTypeSelect) rxTypeSelect.value = '';
      if (rxRouteInput) rxRouteInput.value = 'Oral (PO)';
      if (rxDosageInput) rxDosageInput.value = '';
      if (rxFreqInput) rxFreqInput.value = '';
      if (rxDurInput) rxDurInput.value = '';
      if (rxInstInput) rxInstInput.value = '';
      if (rxPickupInput) rxPickupInput.checked = false;
      setRxFieldsDisabled(false);
      if (rxSubmitBtn) {
        rxSubmitBtn.hidden = false;
        rxSubmitBtn.textContent = 'Add Medication';
      }
      if (rxDeleteBtn) rxDeleteBtn.hidden = true;
      rxModal.hidden = false;
      if (rxNameInput) rxNameInput.focus();
    }

    function openEditOrViewRxModal(rxData, triggerEl) {
      if (!rxData || !rxForm) return;
      lastRxTrigger = triggerEl || null;
      var rxId = rxData.prescription_id;
      if (rxNameInput) rxNameInput.value = rxData.medication_name || '';
      if (rxQtyInput) rxQtyInput.value = rxData.quantity || '';
      if (rxTypeSelect) rxTypeSelect.value = '';
      if (rxRouteInput) rxRouteInput.value = rxData.route || 'Oral (PO)';
      if (rxDosageInput) rxDosageInput.value = rxData.dosage || '';
      if (rxFreqInput) rxFreqInput.value = rxData.frequency || '';
      if (rxDurInput) rxDurInput.value = rxData.duration || '';
      if (rxInstInput) rxInstInput.value = rxData.instructions || '';
      if (rxPickupInput) rxPickupInput.checked = Number(rxData.is_clinic_pickup_only) === 1;

      if (canEdit) {
        rxForm.action = '/vet/clinical/consultations/' + recordId + '/prescriptions/' + rxId + '/update';
        if (rxDeleteForm) {
          rxDeleteForm.action = '/vet/clinical/consultations/' + recordId + '/prescriptions/' + rxId + '/delete';
        }
        if (rxTitle) rxTitle.textContent = 'Edit Medication (' + (rxData.prescription_number || '') + ')';
        if (rxSubtitle) rxSubtitle.textContent = 'Update or delete this prescribed medication while the consultation is open.';
        setRxFieldsDisabled(false);
        if (rxSubmitBtn) {
          rxSubmitBtn.hidden = false;
          rxSubmitBtn.textContent = 'Save Changes';
        }
        if (rxDeleteBtn) rxDeleteBtn.hidden = false;
      } else {
        if (rxTitle) rxTitle.textContent = 'Medication Details (' + (rxData.prescription_number || '') + ')';
        if (rxSubtitle) rxSubtitle.textContent = 'Read-only prescription view.';
        setRxFieldsDisabled(true);
        if (rxSubmitBtn) rxSubmitBtn.hidden = true;
        if (rxDeleteBtn) rxDeleteBtn.hidden = true;
      }

      rxModal.hidden = false;
      if (canEdit && rxNameInput) {
        rxNameInput.focus();
      }
    }

    document.querySelectorAll('[data-vc-rx-open-add]').forEach(function (btn) {
      btn.addEventListener('click', function () {
        openAddRxModal(btn);
      });
    });

    document.querySelectorAll('[data-vc-rx-stop-prop]').forEach(function (el) {
      el.addEventListener('click', function (ev) {
        ev.stopPropagation();
      });
      el.addEventListener('keydown', function (ev) {
        ev.stopPropagation();
      });
    });

    document.querySelectorAll('[data-vc-rx-card]').forEach(function (card) {
      function handleOpen() {
        var raw = card.getAttribute('data-rx-json');
        if (!raw) return;
        try {
          var parsed = JSON.parse(raw);
          openEditOrViewRxModal(parsed, card);
        } catch (e) {}
      }
      card.addEventListener('click', handleOpen);
      card.addEventListener('keydown', function (ev) {
        if (ev.key === 'Enter' || ev.key === ' ') {
          ev.preventDefault();
          handleOpen();
        }
      });
    });

    if (rxDeleteBtn && rxDeleteForm) {
      rxDeleteBtn.addEventListener('click', function () {
        if (!canEdit) return;
        if (window.confirm('Delete this prescribed medication from the consultation?')) {
          saveConsultationViewState('section-06');
          rxDeleteForm.submit();
        }
      });
    }

    rxCloseBtns.forEach(function (btn) {
      btn.addEventListener('click', closeRxModal);
    });

    rxModal.addEventListener('click', function (ev) {
      if (ev.target === rxModal) {
        closeRxModal();
      }
    });

    document.addEventListener('keydown', function (ev) {
      if (ev.key === 'Escape' && !rxModal.hidden) {
        ev.preventDefault();
        closeRxModal();
      }
    });
  }

  // ---------------------------------------------------------------------------
  // 6. Follow-Up Visit Tab Confirmation Pop-Up & Follow-Up Tab Removal
  // ---------------------------------------------------------------------------
  var newVisitModal = document.querySelector('[data-vc-new-visit-modal]');
  var newVisitForm = document.querySelector('[data-vc-new-visit-form]');
  var newVisitTrigger = document.querySelector('[data-vc-new-visit-trigger]');
  if (newVisitModal && newVisitForm && newVisitTrigger) {
    var confirmNewVisitBtn = newVisitModal.querySelector('[data-vc-new-visit-confirm]');
    var closeNewVisitBtns = newVisitModal.querySelectorAll('[data-vc-new-visit-close]');

    function closeNewVisitModal() {
      if (newVisitModal.hidden) return;
      newVisitModal.hidden = true;
      newVisitTrigger.focus();
    }

    newVisitTrigger.addEventListener('click', function () {
      newVisitModal.hidden = false;
      if (confirmNewVisitBtn) confirmNewVisitBtn.focus();
    });

    if (confirmNewVisitBtn) {
      confirmNewVisitBtn.addEventListener('click', function () {
        newVisitModal.hidden = true;
        newVisitForm.submit();
      });
    }

    closeNewVisitBtns.forEach(function (btn) {
      btn.addEventListener('click', closeNewVisitModal);
    });

    newVisitModal.addEventListener('click', function (ev) {
      if (ev.target === newVisitModal) {
        closeNewVisitModal();
      }
    });

    document.addEventListener('keydown', function (ev) {
      if (ev.key === 'Escape' && !newVisitModal.hidden) {
        ev.preventDefault();
        closeNewVisitModal();
      }
    });
  }

  var delVisitForm = document.querySelector('[data-vc-del-visit-form]');
  if (delVisitForm) {
    document.querySelectorAll('[data-vc-del-visit-btn]').forEach(function (btn) {
      btn.addEventListener('click', function (ev) {
        ev.preventDefault();
        ev.stopPropagation();
        var url = btn.getAttribute('data-del-url') || '';
        var label = btn.getAttribute('data-visit-label') || 'this follow-up visit';
        if (!url) return;
        if (window.confirm('Remove ' + label + ' tab from this consultation?')) {
          delVisitForm.action = url;
          delVisitForm.submit();
        }
      });
    });
  }
})();
