/**
 * PawCariño Veterinary Clinic — Staff Consultation Progressive Enhancement JS
 * 1. Collapsible gated section accordions (all 6 sections collapsed by default).
 * 2. Section 01 on-demand omission-reason confirmation modal.
 * 3. Section 05 dynamic multi-test order builder with conditional external referral fields.
 */
(function () {
  'use strict';

  // ---------------------------------------------------------------------------
  // 0. Toast Helper & In-Place AJAX Section Updates (No Full-Page Rerender)
  // ---------------------------------------------------------------------------
  var consultRoot = document.querySelector('[data-vc-consultation]');

  function showConsultationToast(message, isError) {
    if (!message) return;
    var existing = document.querySelector('[data-vc-ajax-toast]');
    if (existing && existing.parentNode) {
      existing.parentNode.removeChild(existing);
    }
    var toast = document.createElement('div');
    toast.setAttribute('data-vc-ajax-toast', '1');
    toast.setAttribute('role', isError ? 'alert' : 'status');
    toast.style.cssText =
      'position:fixed;right:1.25rem;bottom:1.25rem;z-index:9999;max-width:420px;' +
      'padding:0.85rem 1.1rem;border-radius:10px;font-size:0.9rem;line-height:1.4;' +
      'box-shadow:0 10px 30px rgba(15,23,42,0.16);display:flex;align-items:center;gap:0.75rem;' +
      (isError
        ? 'background:#fef2f2;color:#991b1b;border:1px solid #fecaca;'
        : 'background:#f0fdf4;color:#14532d;border:1px solid #bbf7d0;');

    var textSpan = document.createElement('span');
    textSpan.textContent = message;
    var closeBtn = document.createElement('button');
    closeBtn.type = 'button';
    closeBtn.textContent = '\u00d7';
    closeBtn.setAttribute('aria-label', 'Dismiss notification');
    closeBtn.style.cssText =
      'background:none;border:0;color:inherit;font-size:1.15rem;cursor:pointer;padding:0 0.2rem;line-height:1;';
    closeBtn.addEventListener('click', function () {
      if (toast.parentNode) toast.parentNode.removeChild(toast);
    });

    toast.appendChild(textSpan);
    toast.appendChild(closeBtn);
    document.body.appendChild(toast);
    window.setTimeout(function () {
      if (toast.parentNode) toast.parentNode.removeChild(toast);
    }, 5500);
  }

  function isInPlaceSectionForm(form) {
    if (!form || !consultRoot) return false;
    if (form.closest('.vc-emr-sections')) return true;
    if (
      form.hasAttribute('data-vc-rx-form')
      || form.hasAttribute('data-vc-rx-delete-form')
      || form.hasAttribute('data-vc-addendum-form')
      || form.hasAttribute('data-vc-report-form')
      || form.hasAttribute('data-vc-diag-builder')
      || form.hasAttribute('data-vc-treat-builder')
    ) return true;
    return false;
  }

  function refreshConsultationInPlace(openSectionIds) {
    if (!consultRoot) return Promise.resolve();
    var savedScrollY = window.scrollY || window.pageYOffset || 0;

    return fetch(window.location.href, {
      method: 'GET',
      credentials: 'same-origin',
      headers: { 'X-Requested-With': 'XMLHttpRequest' }
    })
      .then(function (resp) { return resp.text(); })
      .then(function (html) {
        var doc = new DOMParser().parseFromString(html, 'text/html');
        var freshRoot = doc.querySelector('[data-vc-consultation]');
        if (!freshRoot) return;

        consultRoot.classList.add('vc-no-transition');

        var swapSelectors = [
          'header.vc-emr-header',
          'ol.vc-progress-strip',
          '.vc-emr-sections',
          'aside.vc-emr-rail',
          '[data-vc-report-modal]'
        ];
        swapSelectors.forEach(function (sel) {
          var curEl = consultRoot.querySelector(sel);
          var newEl = freshRoot.querySelector(sel);
          if (curEl && newEl) {
            curEl.replaceWith(newEl);
          }
        });

        // Remove omission modal if Section 01 is now completed
        var curOmitModal = consultRoot.querySelector('[data-vc-omission-modal]');
        var freshOmitModal = freshRoot.querySelector('[data-vc-omission-modal]');
        if (curOmitModal && !freshOmitModal) {
          curOmitModal.remove();
        }

        // Restore previously open unlocked sections in place
        (openSectionIds || []).forEach(function (secId) {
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

        bindConsultationSectionHandlers();

        window.requestAnimationFrame(function () {
          try {
            window.scrollTo({ top: savedScrollY, behavior: 'instant' });
          } catch (e) {
            window.scrollTo(0, savedScrollY);
          }
          consultRoot.classList.remove('vc-no-transition');
        });
      });
  }

  function submitConsultationFormAjax(form) {
    if (!form || !consultRoot) return;
    if (form.dataset.vcSubmitting === '1') return;
    form.dataset.vcSubmitting = '1';

    var openSectionIds = [];
    consultRoot.querySelectorAll('[data-vc-sec-acc].is-open').forEach(function (card) {
      if (card.id) openSectionIds.push(card.id);
    });
    var parentSec = form.closest('[data-vc-sec-acc]');
    if (parentSec && parentSec.id && openSectionIds.indexOf(parentSec.id) === -1) {
      openSectionIds.push(parentSec.id);
    } else if (form.closest('[data-vc-rx-modal]') && openSectionIds.indexOf('section-06') === -1) {
      openSectionIds.push('section-06');
    } else if (form.closest('[data-vc-report-modal]') && openSectionIds.indexOf('section-05') === -1) {
      openSectionIds.push('section-05');
    } else if (form.closest('[data-vc-diag-order-modal]') && openSectionIds.indexOf('section-05') === -1) {
      openSectionIds.push('section-05');
    } else if (form.closest('[data-vc-treat-modal]') && openSectionIds.indexOf('section-04') === -1) {
      openSectionIds.push('section-04');
    }

    var submitBtns = form.querySelectorAll('button[type="submit"], input[type="submit"]');
    submitBtns.forEach(function (b) { b.disabled = true; });

    var formData = new FormData(form);
    fetch(form.action, {
      method: 'POST',
      body: formData,
      credentials: 'same-origin',
      headers: {
        'Accept': 'application/json',
        'X-Requested-With': 'XMLHttpRequest'
      }
    })
      .then(function (resp) {
        return resp.json().catch(function () {
          return { ok: false, error: 'Unexpected server response.' };
        }).then(function (data) {
          return { httpOk: resp.ok, data: data };
        });
      })
      .then(function (result) {
        if (!result.httpOk || !result.data || !result.data.ok) {
          var errMsg = (result.data && result.data.error) ? result.data.error : 'Could not save section changes.';
          showConsultationToast(errMsg, true);
          if (form.hasAttribute('data-vc-treat-builder')) {
            var failSubmitBtn = form.querySelector('button[type="submit"]');
            if (failSubmitBtn) {
              failSubmitBtn.classList.remove('vet-shake');
              void failSubmitBtn.offsetWidth;
              failSubmitBtn.classList.add('vet-shake');
            }
          }
          return;
        }
        var rxModalEl = document.querySelector('[data-vc-rx-modal]');
        if (rxModalEl && !rxModalEl.hidden && (form.hasAttribute('data-vc-rx-form') || form.hasAttribute('data-vc-rx-delete-form'))) {
          rxModalEl.hidden = true;
        }
        var addendumModalEl = document.querySelector('[data-vc-addendum-modal]');
        if (addendumModalEl && !addendumModalEl.hidden && form.hasAttribute('data-vc-addendum-form')) {
          addendumModalEl.hidden = true;
          var noteInput = addendumModalEl.querySelector('textarea[name="note_body"]');
          if (noteInput) noteInput.value = '';
        }
        var reportModalEl = document.querySelector('[data-vc-report-modal]');
        if (reportModalEl && !reportModalEl.hidden && form.hasAttribute('data-vc-report-form')) {
          reportModalEl.hidden = true;
        }
        var diagOrderModalEl = document.querySelector('[data-vc-diag-order-modal]');
        if (diagOrderModalEl && !diagOrderModalEl.hidden && form.hasAttribute('data-vc-diag-builder')) {
          diagOrderModalEl.hidden = true;
        }
        var treatModalEl = document.querySelector('[data-vc-treat-modal]');
        if (treatModalEl && !treatModalEl.hidden && form.hasAttribute('data-vc-treat-builder')) {
          treatModalEl.hidden = true;
        }
        return refreshConsultationInPlace(openSectionIds).then(function () {
          showConsultationToast(result.data.message || 'Section saved.', false);
        });
      })
      .catch(function () {
        showConsultationToast('Network error while saving section. Please try again.', true);
      })
      .finally(function () {
        form.dataset.vcSubmitting = '0';
        submitBtns.forEach(function (b) { b.disabled = false; });
      });
  }

  // In-place Nurse-Led Procedure toggle switch (no full-page rerender)
  if (consultRoot) {
    consultRoot.addEventListener('change', function (ev) {
      var toggle = ev.target;
      if (!toggle || !toggle.matches || !toggle.matches('[data-vc-care-track-toggle]')) return;
      var form = toggle.closest('[data-vc-care-track-form]');
      if (!form || form.dataset.vcSubmitting === '1') return;

      var nextChecked = !!toggle.checked;
      var targetTrack = nextChecked ? 'NURSE_LED_PROCEDURE' : 'STANDARD_CONSULTATION';
      var trackInput = form.querySelector('[data-vc-care-track-input]');
      var finalizeBtn = consultRoot.querySelector('[data-vc-finalize-btn]');
      var prevBtnText = finalizeBtn ? finalizeBtn.textContent : '';
      if (trackInput) {
        trackInput.value = targetTrack;
      }
      toggle.setAttribute('aria-checked', nextChecked ? 'true' : 'false');
      form.classList.toggle('is-on', nextChecked);
      if (finalizeBtn) {
        finalizeBtn.textContent = nextChecked ? 'Finalize Visit' : 'Finalize Record';
      }
      form.dataset.vcSubmitting = '1';
      toggle.disabled = true;

      var openSectionIds = [];
      consultRoot.querySelectorAll('[data-vc-sec-acc].is-open').forEach(function (card) {
        if (card.id) openSectionIds.push(card.id);
      });

      var animDelay = new Promise(function (resolve) {
        window.setTimeout(resolve, 260);
      });

      var reqPromise = fetch(form.action, {
        method: 'POST',
        body: new FormData(form),
        credentials: 'same-origin',
        headers: {
          'Accept': 'application/json',
          'X-Requested-With': 'XMLHttpRequest'
        }
      }).then(function (resp) {
        return resp.json().catch(function () {
          return { ok: false, error: 'Unexpected server response.' };
        }).then(function (data) {
          return { httpOk: resp.ok, data: data };
        });
      });

      Promise.all([reqPromise, animDelay])
        .then(function (results) {
          var result = results[0];
          if (!result.httpOk || !result.data || !result.data.ok) {
            toggle.checked = !nextChecked;
            toggle.setAttribute('aria-checked', !nextChecked ? 'true' : 'false');
            form.classList.toggle('is-on', !nextChecked);
            if (trackInput) {
              trackInput.value = !nextChecked ? 'NURSE_LED_PROCEDURE' : 'STANDARD_CONSULTATION';
            }
            if (finalizeBtn && prevBtnText) {
              finalizeBtn.textContent = prevBtnText;
            }
            var errMsg = (result.data && result.data.error) ? result.data.error : 'Could not update care track.';
            showConsultationToast(errMsg, true);
            return;
          }
          return refreshConsultationInPlace(openSectionIds).then(function () {
            showConsultationToast(result.data.message || 'Care track updated.', false);
          });
        })
        .catch(function () {
          toggle.checked = !nextChecked;
          toggle.setAttribute('aria-checked', !nextChecked ? 'true' : 'false');
          form.classList.toggle('is-on', !nextChecked);
          if (finalizeBtn && prevBtnText) {
            finalizeBtn.textContent = prevBtnText;
          }
          showConsultationToast('Network error while updating care track. Please try again.', true);
        })
        .finally(function () {
          form.dataset.vcSubmitting = '0';
          toggle.disabled = false;
        });
    });
  }

  if (consultRoot) {
    consultRoot.addEventListener('submit', function (ev) {
      if (ev.defaultPrevented) return;
      var form = ev.target;
      if (!form || form.tagName !== 'FORM') return;
      if (isInPlaceSectionForm(form)) {
        ev.preventDefault();
        submitConsultationFormAjax(form);
      }
    });
  }

  function bindConsultationSectionHandlers() {
  // ---------------------------------------------------------------------------
  // 1. Collapsible Staff Section Accordions (Collapsed by Default)
  // ---------------------------------------------------------------------------
  document.querySelectorAll('[data-vc-sec-acc]').forEach(function (card) {
    if (card.dataset.vcAccBound === '1') return;
    card.dataset.vcAccBound = '1';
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
  if (intakeForm && intakeForm.dataset.vcIntakeBound !== '1') {
    intakeForm.dataset.vcIntakeBound = '1';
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
      submitConsultationFormAjax(intakeForm);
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
  // 3. Section 05 Two-Step Order Modal + Focused Upload Modal
  // ---------------------------------------------------------------------------
  var diagModal = document.querySelector('[data-vc-diag-order-modal]');
  var diagBuilder = diagModal ? diagModal.querySelector('[data-vc-diag-builder]') : null;

  if (diagModal && diagBuilder) {
    var step1El = diagModal.querySelector('[data-vc-diag-step="1"]');
    var step2El = diagModal.querySelector('[data-vc-diag-step="2"]');
    var modalSubtitle = diagModal.querySelector('[data-vc-diag-modal-subtitle]');
    var locBadge = diagModal.querySelector('[data-vc-diag-selected-loc-badge]');
    var nextBtn = diagModal.querySelector('[data-vc-diag-next]');
    var backBtn = diagModal.querySelector('[data-vc-diag-back]');
    var confirmBtn = diagModal.querySelector('[data-vc-diag-confirm]');
    var closeOrderBtns = diagModal.querySelectorAll('[data-vc-diag-order-close]');
    var rowsHost = diagBuilder.querySelector('[data-vc-diag-rows]');
    var addBtn = diagBuilder.querySelector('[data-vc-diag-add]');
    var lastOrderTrigger = null;

    function syncOrderReferralScope() {
      var checkedLoc = diagBuilder.querySelector('[data-vc-diag-order-location]:checked');
      var isExternal = checkedLoc && checkedLoc.value === 'EXTERNAL_REFERRAL';
      var refBox = diagBuilder.querySelector('[data-vc-diag-referral-fields]');
      var facInput = diagBuilder.querySelector('[data-vc-diag-facility]');
      if (refBox) refBox.hidden = !isExternal;
      if (facInput) {
        facInput.required = !!isExternal;
        if (!isExternal) facInput.value = '';
      }
      if (locBadge) {
        locBadge.textContent = isExternal ? 'External Referral' : 'In-House';
      }
    }

    function setOrderModalStep(step) {
      var isStep2 = step === 2;
      if (step1El) step1El.hidden = isStep2;
      if (step2El) step2El.hidden = !isStep2;
      if (nextBtn) nextBtn.hidden = isStep2;
      if (confirmBtn) confirmBtn.hidden = !isStep2;
      if (backBtn) backBtn.hidden = !isStep2;
      if (modalSubtitle) {
        modalSubtitle.textContent = isStep2
          ? 'Step 2 of 2 · Enter diagnostic test details and confirm.'
          : 'Step 1 of 2 · Select where the test(s) will be performed.';
      }
      if (isStep2) {
        syncOrderReferralScope();
        var facInput = diagBuilder.querySelector('[data-vc-diag-facility]');
        var firstTest = diagBuilder.querySelector('[data-vc-diag-row] input[type="text"]');
        if (facInput && facInput.required && !facInput.value.trim()) {
          facInput.focus();
        } else if (firstTest) {
          firstTest.focus();
        }
      }
    }

    function resetDiagOrderModal() {
      var inHouseRadio = diagBuilder.querySelector('[data-vc-diag-order-location][value="IN_HOUSE"]');
      if (inHouseRadio) inHouseRadio.checked = true;
      syncOrderReferralScope();
      if (rowsHost) {
        rowsHost.querySelectorAll('[data-vc-diag-row]').forEach(function (row, idx) {
          if (idx > 0) {
            row.remove();
          } else {
            row.querySelectorAll('input').forEach(function (inp) { if (!inp.readOnly) inp.value = ''; });
            row.querySelectorAll('select').forEach(function (sel) { sel.selectedIndex = 0; });
            var rmBtn = row.querySelector('[data-vc-diag-remove]');
            if (rmBtn) rmBtn.hidden = true;
          }
        });
      }
      setOrderModalStep(1);
    }

    function closeDiagOrderModal() {
      if (diagModal.hidden) return;
      diagModal.hidden = true;
      if (lastOrderTrigger && typeof lastOrderTrigger.focus === 'function') {
        lastOrderTrigger.focus();
      }
    }

    document.querySelectorAll('[data-vc-diag-order-open]').forEach(function (btn) {
      if (btn.dataset.vcDiagOpenBound === '1') return;
      btn.dataset.vcDiagOpenBound = '1';
      btn.addEventListener('click', function () {
        lastOrderTrigger = btn;
        resetDiagOrderModal();
        diagModal.hidden = false;
      });
    });

    if (diagModal.dataset.vcDiagModalBound !== '1') {
      diagModal.dataset.vcDiagModalBound = '1';

      if (nextBtn) {
        nextBtn.addEventListener('click', function () {
          setOrderModalStep(2);
        });
      }
      if (backBtn) {
        backBtn.addEventListener('click', function () {
          setOrderModalStep(1);
        });
      }
      closeOrderBtns.forEach(function (btn) {
        btn.addEventListener('click', closeDiagOrderModal);
      });
      diagModal.addEventListener('click', function (ev) {
        if (ev.target === diagModal) closeDiagOrderModal();
      });
      document.addEventListener('keydown', function (ev) {
        if (ev.key === 'Escape' && !diagModal.hidden) {
          ev.preventDefault();
          closeDiagOrderModal();
        }
      });

      function reindexDiagRows() {
        if (!rowsHost) return;
        var rows = rowsHost.querySelectorAll('[data-vc-diag-row]');
        var showRemove = rows.length > 1;
        rows.forEach(function (row, idx) {
          var rmBtn = row.querySelector('[data-vc-diag-remove]');
          if (rmBtn) rmBtn.hidden = !showRemove;
          row.querySelectorAll('[name]').forEach(function (field) {
            var currentName = field.getAttribute('name') || '';
            var updatedName = currentName.replace(/^tests\[\d+\]/, 'tests[' + idx + ']');
            field.setAttribute('name', updatedName);
          });
        });
      }

      function bindDiagRow(row) {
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
            if (!inp.readOnly) inp.value = '';
          });
          clone.querySelectorAll('select').forEach(function (sel) {
            sel.selectedIndex = 0;
          });
          rowsHost.appendChild(clone);
          bindDiagRow(clone);
          reindexDiagRows();
          if (typeof clone.scrollIntoView === 'function') {
            clone.scrollIntoView({ block: 'nearest', behavior: 'smooth' });
          }
          var nameInput = clone.querySelector('input[type="text"]');
          if (nameInput) nameInput.focus();
        });
      }
    }
  }

  // Cancel Order confirmation
  document.querySelectorAll('[data-vc-diag-cancel-form]').forEach(function (cForm) {
    if (cForm.dataset.vcCancelBound === '1') return;
    cForm.dataset.vcCancelBound = '1';
    cForm.addEventListener('submit', function (ev) {
      if (!window.confirm('Cancel this ordered diagnostic test?')) {
        ev.preventDefault();
      }
    });
  });

  // Focused Report Upload / Supersede Modal
  var reportModal = document.querySelector('[data-vc-report-modal]');
  if (reportModal) {
    var rRecordId = reportModal.getAttribute('data-record-id') || '';
    var todayManila = reportModal.getAttribute('data-today-manila') || '';
    var pendingTestsRaw = reportModal.getAttribute('data-pending-tests') || '[]';
    var pendingTests = [];
    try { pendingTests = JSON.parse(pendingTestsRaw); } catch (e) { pendingTests = []; }

    var rForm = reportModal.querySelector('[data-vc-report-form]');
    var rTitle = reportModal.querySelector('[data-vc-report-modal-title]');
    var rSub = reportModal.querySelector('[data-vc-report-modal-subtitle]');
    var rPrimaryTest = reportModal.querySelector('[data-vc-report-primary-test]');
    var rFileInput = reportModal.querySelector('#vc-report-file');
    var rDateInput = reportModal.querySelector('#vc-report-date');
    var rFacilityInput = reportModal.querySelector('#vc-report-facility');
    var rSupWrap = reportModal.querySelector('[data-vc-report-supersede-wrap]');
    var rSupInput = reportModal.querySelector('#vc-report-supersede-reason');
    var rExtraWrap = reportModal.querySelector('[data-vc-report-extra-wrap]');
    var rExtraList = reportModal.querySelector('[data-vc-report-extra-list]');
    var rSubmitBtn = reportModal.querySelector('[data-vc-report-submit]');
    var rCloseBtns = reportModal.querySelectorAll('[data-vc-report-close]');
    var lastReportTrigger = null;

    function closeReportModal() {
      if (reportModal.hidden) return;
      reportModal.hidden = true;
      if (lastReportTrigger && typeof lastReportTrigger.focus === 'function') {
        lastReportTrigger.focus();
      }
    }

    function openReportModal(mode, opts, triggerEl) {
      if (!rForm) return;
      lastReportTrigger = triggerEl || null;
      if (rFileInput) rFileInput.value = '';
      if (rDateInput) rDateInput.value = todayManila;
      if (rPrimaryTest) rPrimaryTest.value = String(opts.testId || '');

      var isInHouse = String(opts.testLocation || 'IN_HOUSE').toUpperCase() === 'IN_HOUSE';
      if (rFacilityInput) {
        rFacilityInput.value = isInHouse ? 'In-House' : String(opts.facilityName || '');
      }

      if (mode === 'supersede') {
        rForm.action = '/vet/clinical/reports/' + opts.reportId + '/supersede';
        if (rTitle) rTitle.textContent = 'Supersede Diagnostic Report';
        if (rSub) rSub.textContent = 'Replace the active report file for ' + (opts.testName || 'this test') + '.';
        if (rSupWrap) rSupWrap.hidden = false;
        if (rSupInput) { rSupInput.required = true; rSupInput.value = ''; }
        if (rExtraWrap) rExtraWrap.hidden = true;
        if (rExtraList) rExtraList.textContent = '';
        if (rSubmitBtn) rSubmitBtn.textContent = 'Upload Replacement';
      } else {
        rForm.action = '/vet/clinical/consultations/' + rRecordId + '/reports/upload';
        if (rTitle) rTitle.textContent = 'Upload Diagnostic Report';
        if (rSub) rSub.textContent = 'Pre-linked to ' + (opts.testName || 'selected test') + '.';
        if (rSupWrap) rSupWrap.hidden = true;
        if (rSupInput) { rSupInput.required = false; rSupInput.value = ''; }
        if (rSubmitBtn) rSubmitBtn.textContent = 'Upload Report';

        // Combined report support: show checkbox list ONLY when 2+ pending tests exist
        var otherPending = pendingTests.filter(function (pt) {
          return Number(pt.id) !== Number(opts.testId);
        });
        if (rExtraWrap && rExtraList) {
          rExtraList.textContent = '';
          if (pendingTests.length >= 2 && otherPending.length > 0) {
            otherPending.forEach(function (pt) {
              var lbl = document.createElement('label');
              lbl.className = 'vc-check-inline';
              var cb = document.createElement('input');
              cb.type = 'checkbox';
              cb.name = 'test_ids[]';
              cb.value = String(pt.id);
              var txt = document.createElement('span');
              txt.textContent = pt.name;
              lbl.appendChild(cb);
              lbl.appendChild(txt);
              rExtraList.appendChild(lbl);
            });
            rExtraWrap.hidden = false;
          } else {
            rExtraWrap.hidden = true;
          }
        }
      }

      reportModal.hidden = false;
      if (rFileInput) rFileInput.focus();
    }

    document.querySelectorAll('[data-vc-report-open-upload]').forEach(function (btn) {
      if (btn.dataset.vcRepBtnBound === '1') return;
      btn.dataset.vcRepBtnBound = '1';
      btn.addEventListener('click', function () {
        openReportModal('upload', {
          testId: btn.getAttribute('data-test-id') || '',
          testName: btn.getAttribute('data-test-name') || '',
          testLocation: btn.getAttribute('data-test-location') || 'IN_HOUSE',
          facilityName: btn.getAttribute('data-facility-name') || ''
        }, btn);
      });
    });

    document.querySelectorAll('[data-vc-report-open-supersede]').forEach(function (btn) {
      if (btn.dataset.vcRepBtnBound === '1') return;
      btn.dataset.vcRepBtnBound = '1';
      btn.addEventListener('click', function () {
        openReportModal('supersede', {
          reportId: btn.getAttribute('data-report-id') || '',
          testId: btn.getAttribute('data-test-id') || '',
          testName: btn.getAttribute('data-test-name') || '',
          testLocation: btn.getAttribute('data-test-location') || 'IN_HOUSE',
          facilityName: btn.getAttribute('data-facility-name') || ''
        }, btn);
      });
    });

    if (reportModal.dataset.vcRepModalBound !== '1') {
      reportModal.dataset.vcRepModalBound = '1';
      rCloseBtns.forEach(function (btn) {
        btn.addEventListener('click', closeReportModal);
      });
      reportModal.addEventListener('click', function (ev) {
        if (ev.target === reportModal) closeReportModal();
      });
      document.addEventListener('keydown', function (ev) {
        if (ev.key === 'Escape' && !reportModal.hidden) {
          ev.preventDefault();
          closeReportModal();
        }
      });
    }
  }

  // ---------------------------------------------------------------------------
  // 4. Section 04 Log In-Clinic Treatment Modal + Dynamic Batch Builder
  // ---------------------------------------------------------------------------
  var treatModal = document.querySelector('[data-vc-treat-modal]');
  var treatBuilder = treatModal ? treatModal.querySelector('[data-vc-treat-builder]') : document.querySelector('[data-vc-treat-builder]');
  if (treatBuilder) {
    var treatHost = treatBuilder.querySelector('[data-vc-treat-rows]');
    var treatAddBtn = treatBuilder.querySelector('[data-vc-treat-add]');
    var lastTreatTrigger = null;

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

    function resetTreatModal() {
      if (!treatHost) return;
      treatHost.querySelectorAll('[data-vc-treat-row]').forEach(function (row, idx) {
        if (idx > 0) {
          row.remove();
        } else {
          row.querySelectorAll('input').forEach(function (inp) {
            if (inp.type === 'checkbox') {
              inp.checked = false;
            } else if (!inp.readOnly) {
              inp.value = '';
            }
          });
          row.querySelectorAll('select').forEach(function (sel) {
            sel.selectedIndex = 0;
          });
        }
      });
      reindexTreatRows();
    }

    function closeTreatModal() {
      if (!treatModal || treatModal.hidden) return;
      treatModal.hidden = true;
      if (lastTreatTrigger && typeof lastTreatTrigger.focus === 'function') {
        lastTreatTrigger.focus();
      }
    }

    if (treatModal) {
      document.querySelectorAll('[data-vc-treat-open]').forEach(function (btn) {
        if (btn.dataset.vcTreatOpenBound === '1') return;
        btn.dataset.vcTreatOpenBound = '1';
        btn.addEventListener('click', function () {
          lastTreatTrigger = btn;
          resetTreatModal();
          treatModal.hidden = false;
          var firstNameInput = treatBuilder.querySelector('[data-vc-treat-row] input[name$="[treatment_name]"]');
          if (firstNameInput) firstNameInput.focus();
        });
      });

      if (treatModal.dataset.vcTreatModalBound !== '1') {
        treatModal.dataset.vcTreatModalBound = '1';
        treatModal.querySelectorAll('[data-vc-treat-close]').forEach(function (btn) {
          btn.addEventListener('click', closeTreatModal);
        });
        treatModal.addEventListener('click', function (ev) {
          if (ev.target === treatModal) closeTreatModal();
        });
        document.addEventListener('keydown', function (ev) {
          if (ev.key === 'Escape' && !treatModal.hidden) {
            ev.preventDefault();
            closeTreatModal();
          }
        });
      }
    }

    if (treatBuilder.dataset.vcTreatBound !== '1') {
      treatBuilder.dataset.vcTreatBound = '1';

      var treatSubmitBtn = treatBuilder.querySelector('button[type="submit"]');
      var treatShakeTimer = null;
      function shakeTreatSubmit() {
        if (!treatSubmitBtn) return;
        treatSubmitBtn.classList.remove('vet-shake');
        void treatSubmitBtn.offsetWidth;
        treatSubmitBtn.classList.add('vet-shake');
        if (treatShakeTimer) window.clearTimeout(treatShakeTimer);
        treatShakeTimer = window.setTimeout(function () {
          treatSubmitBtn.classList.remove('vet-shake');
        }, 360);
      }

      var invalidShakePending = false;
      treatBuilder.addEventListener('invalid', function () {
        if (invalidShakePending) return;
        invalidShakePending = true;
        shakeTreatSubmit();
        window.setTimeout(function () {
          invalidShakePending = false;
        }, 50);
      }, true);

      treatBuilder.addEventListener('submit', function (ev) {
        var missingField = null;
        treatBuilder.querySelectorAll('[required]').forEach(function (field) {
          if (missingField) return;
          if (typeof field.value === 'string' && field.value.trim() === '') {
            field.value = '';
            missingField = field;
          }
        });
        if (missingField) {
          ev.preventDefault();
          ev.stopImmediatePropagation();
          shakeTreatSubmit();
          if (typeof treatBuilder.reportValidity === 'function') {
            treatBuilder.reportValidity();
          } else {
            missingField.focus();
          }
        }
      });

      treatBuilder.addEventListener('input', function (ev) {
        var target = ev.target;
        if (!target || !target.hasAttribute('data-vc-uppercase')) return;
        var start = target.selectionStart;
        var end = target.selectionEnd;
        var upper = target.value.toUpperCase();
        if (target.value !== upper) {
          target.value = upper;
          if (typeof start === 'number' && typeof end === 'number') {
            target.setSelectionRange(start, end);
          }
        }
      });

      var TREAT_ROUTES = [
        'Subcutaneous (SC)',
        'Intravenous (IV)',
        'Intramuscular (IM)',
        'Oral (PO)',
        'Topical',
        'Ophthalmic (Eye)',
        'Otic (Ear)',
        'Intranasal (IN)',
        'Intradermal (ID)',
        'Inhaled',
        'Rectal (PR)',
        'Sublingual (SL)',
        'Transdermal',
        'Intraosseous (IO)',
        'Intraperitoneal (IP)',
        'Intralesional',
        'Epidural',
        'Wound Irrigation'
      ];

      function bindRouteCombo(row) {
        var combo = row.querySelector('[data-vc-route-combo]');
        if (!combo || combo.dataset.vcRouteBound === '1') return;
        combo.dataset.vcRouteBound = '1';

        var input = combo.querySelector('[data-vc-route-input]');
        var menu = combo.querySelector('[data-vc-route-menu]');
        if (!input || !menu) return;

        var activeIdx = -1;
        var currentMatches = [];

        function closeMenu() {
          menu.hidden = true;
          input.setAttribute('aria-expanded', 'false');
          activeIdx = -1;
        }

        function setActive(idx) {
          var items = menu.querySelectorAll('.vc-combo-item');
          items.forEach(function (el, i) {
            el.classList.toggle('is-active', i === idx);
          });
          activeIdx = idx;
          if (idx >= 0 && items[idx] && typeof items[idx].scrollIntoView === 'function') {
            items[idx].scrollIntoView({ block: 'nearest' });
          }
        }

        function renderMenu(filterText) {
          var q = (filterText || '').trim().toLowerCase();
          currentMatches = TREAT_ROUTES.filter(function (route) {
            return q === '' || route.toLowerCase().indexOf(q) !== -1;
          });

          menu.innerHTML = '';
          if (currentMatches.length === 0) {
            var emptyEl = document.createElement('div');
            emptyEl.className = 'vc-combo-empty';
            emptyEl.textContent = 'Custom route: "' + filterText.trim() + '"';
            menu.appendChild(emptyEl);
          } else {
            currentMatches.forEach(function (route, i) {
              var btn = document.createElement('button');
              btn.type = 'button';
              btn.className = 'vc-combo-item';
              btn.setAttribute('role', 'option');
              btn.textContent = route;
              btn.addEventListener('mousedown', function (ev) {
                ev.preventDefault();
                input.value = route;
                closeMenu();
              });
              btn.addEventListener('mouseenter', function () {
                setActive(i);
              });
              menu.appendChild(btn);
            });
          }

          menu.hidden = false;
          input.setAttribute('aria-expanded', 'true');
          activeIdx = currentMatches.length > 0 ? 0 : -1;
          if (activeIdx === 0) setActive(0);
        }

        input.addEventListener('focus', function () {
          renderMenu(input.value);
        });
        input.addEventListener('click', function () {
          if (menu.hidden) renderMenu(input.value);
        });
        input.addEventListener('input', function () {
          renderMenu(input.value);
        });
        input.addEventListener('blur', function () {
          window.setTimeout(closeMenu, 120);
        });
        input.addEventListener('keydown', function (ev) {
          if (ev.key === 'ArrowDown') {
            ev.preventDefault();
            if (menu.hidden) {
              renderMenu(input.value);
            } else if (currentMatches.length > 0) {
              setActive((activeIdx + 1) % currentMatches.length);
            }
          } else if (ev.key === 'ArrowUp') {
            ev.preventDefault();
            if (!menu.hidden && currentMatches.length > 0) {
              setActive((activeIdx - 1 + currentMatches.length) % currentMatches.length);
            }
          } else if (ev.key === 'Enter' && !menu.hidden && activeIdx >= 0 && currentMatches[activeIdx]) {
            ev.preventDefault();
            input.value = currentMatches[activeIdx];
            closeMenu();
          } else if (ev.key === 'Escape' && !menu.hidden) {
            ev.preventDefault();
            ev.stopPropagation();
            closeMenu();
          }
        });
      }

      function bindTreatRow(row) {
        bindRouteCombo(row);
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
          clone.querySelectorAll('[data-vc-route-combo]').forEach(function (combo) {
            delete combo.dataset.vcRouteBound;
            var menu = combo.querySelector('[data-vc-route-menu]');
            if (menu) {
              menu.hidden = true;
              menu.innerHTML = '';
            }
            var inp = combo.querySelector('[data-vc-route-input]');
            if (inp) inp.setAttribute('aria-expanded', 'false');
          });
          treatHost.appendChild(clone);
          bindTreatRow(clone);
          reindexTreatRows();
          if (typeof clone.scrollIntoView === 'function') {
            clone.scrollIntoView({ block: 'nearest', behavior: 'smooth' });
          }
          var nameInput = clone.querySelector('input[name$="[treatment_name]"]') || clone.querySelector('input[type="text"]');
          if (nameInput) {
            nameInput.focus();
          }
        });
      }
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
      if (btn.dataset.vcRxBtnBound === '1') return;
      btn.dataset.vcRxBtnBound = '1';
      btn.addEventListener('click', function () {
        openAddRxModal(btn);
      });
    });

    document.querySelectorAll('[data-vc-rx-stop-prop]').forEach(function (el) {
      if (el.dataset.vcRxStopBound === '1') return;
      el.dataset.vcRxStopBound = '1';
      el.addEventListener('click', function (ev) {
        ev.stopPropagation();
      });
      el.addEventListener('keydown', function (ev) {
        ev.stopPropagation();
      });
    });

    document.querySelectorAll('[data-vc-rx-card]').forEach(function (card) {
      if (card.dataset.vcRxCardBound === '1') return;
      card.dataset.vcRxCardBound = '1';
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

    if (rxModal.dataset.vcRxModalBound !== '1') {
      rxModal.dataset.vcRxModalBound = '1';
      if (rxDeleteBtn && rxDeleteForm) {
        rxDeleteBtn.addEventListener('click', function () {
          if (!canEdit) return;
          if (window.confirm('Delete this prescribed medication from the consultation?')) {
            submitConsultationFormAjax(rxDeleteForm);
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
  }

  // ---------------------------------------------------------------------------
  // 6. Follow-Up Visit Tab Confirmation Pop-Up & Follow-Up Tab Removal
  // ---------------------------------------------------------------------------
  var newVisitModal = document.querySelector('[data-vc-new-visit-modal]');
  var newVisitForm = document.querySelector('[data-vc-new-visit-form]');
  var newVisitTrigger = document.querySelector('[data-vc-new-visit-trigger]');
  if (newVisitModal && newVisitForm && newVisitTrigger && newVisitTrigger.dataset.vcNewVisitBound !== '1') {
    newVisitTrigger.dataset.vcNewVisitBound = '1';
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
      if (btn.dataset.vcDelBound === '1') return;
      btn.dataset.vcDelBound = '1';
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
  // ---------------------------------------------------------------------------
  // 7. Post-Finalization Addendum Modal (+ Add Addendum)
  // ---------------------------------------------------------------------------
  var addendumModal = document.querySelector('[data-vc-addendum-modal]');
  if (addendumModal) {
    var addendumNoteInput = addendumModal.querySelector('textarea[name="note_body"]');
    var addendumCloseBtns = addendumModal.querySelectorAll('[data-vc-addendum-close]');
    var lastAddendumTrigger = null;

    function closeAddendumModal() {
      if (addendumModal.hidden) return;
      addendumModal.hidden = true;
      if (lastAddendumTrigger && typeof lastAddendumTrigger.focus === 'function') {
        lastAddendumTrigger.focus();
      }
    }

    document.querySelectorAll('[data-vc-addendum-open]').forEach(function (btn) {
      if (btn.dataset.vcAddendumBtnBound === '1') return;
      btn.dataset.vcAddendumBtnBound = '1';
      btn.addEventListener('click', function () {
        lastAddendumTrigger = btn;
        if (addendumNoteInput) addendumNoteInput.value = '';
        addendumModal.hidden = false;
        if (addendumNoteInput) addendumNoteInput.focus();
      });
    });

    if (addendumModal.dataset.vcAddendumModalBound !== '1') {
      addendumModal.dataset.vcAddendumModalBound = '1';
      addendumCloseBtns.forEach(function (btn) {
        btn.addEventListener('click', closeAddendumModal);
      });
      addendumModal.addEventListener('click', function (ev) {
        if (ev.target === addendumModal) {
          closeAddendumModal();
        }
      });
      document.addEventListener('keydown', function (ev) {
        if (ev.key === 'Escape' && !addendumModal.hidden) {
          ev.preventDefault();
          closeAddendumModal();
        }
      });
    }
  }

  // ---------------------------------------------------------------------------
  // 7b. Close Consultation as Incomplete Modal (Vet Only, Mandatory Reason)
  // ---------------------------------------------------------------------------
  var closeIncModal = document.querySelector('[data-vc-close-incomplete-modal]');
  if (closeIncModal) {
    var closeIncReason = closeIncModal.querySelector('textarea[name="closed_incomplete_reason"]');
    var closeIncCloseBtns = closeIncModal.querySelectorAll('[data-vc-close-incomplete-close]');
    var lastCloseIncTrigger = null;

    function closeIncompleteModal() {
      if (closeIncModal.hidden) return;
      closeIncModal.hidden = true;
      if (lastCloseIncTrigger && typeof lastCloseIncTrigger.focus === 'function') {
        lastCloseIncTrigger.focus();
      }
    }

    document.querySelectorAll('[data-vc-close-incomplete-open]').forEach(function (btn) {
      if (btn.dataset.vcCloseIncBtnBound === '1') return;
      btn.dataset.vcCloseIncBtnBound = '1';
      btn.addEventListener('click', function () {
        lastCloseIncTrigger = btn;
        if (closeIncReason) closeIncReason.value = '';
        closeIncModal.hidden = false;
        if (closeIncReason) closeIncReason.focus();
      });
    });

    if (closeIncModal.dataset.vcCloseIncModalBound !== '1') {
      closeIncModal.dataset.vcCloseIncModalBound = '1';
      closeIncCloseBtns.forEach(function (btn) {
        btn.addEventListener('click', closeIncompleteModal);
      });
      closeIncModal.addEventListener('click', function (ev) {
        if (ev.target === closeIncModal) {
          closeIncompleteModal();
        }
      });
      document.addEventListener('keydown', function (ev) {
        if (ev.key === 'Escape' && !closeIncModal.hidden) {
          ev.preventDefault();
          closeIncompleteModal();
        }
      });
    }
  }

  // ---------------------------------------------------------------------------
  // 8. Section 06 Recommend Follow-Up Checkbox Toggle
  // ---------------------------------------------------------------------------
  document.querySelectorAll('[data-vc-followup-toggle]').forEach(function (wrap) {
    if (wrap.dataset.vcFollowupBound === '1') return;
    wrap.dataset.vcFollowupBound = '1';

    var checkbox = wrap.querySelector('[data-vc-followup-checkbox]');
    var fieldWrap = wrap.querySelector('[data-vc-followup-field]');
    var textInput = wrap.querySelector('[data-vc-followup-text]');
    if (!checkbox || !fieldWrap || !textInput) return;

    function syncFollowUpToggle(shouldFocus) {
      var on = !!checkbox.checked;
      fieldWrap.hidden = !on;
      textInput.disabled = !on;
      if (!on) {
        textInput.value = '';
      } else if (shouldFocus) {
        textInput.focus();
      }
    }

    checkbox.addEventListener('change', function () {
      syncFollowUpToggle(true);
    });
    syncFollowUpToggle(false);
  });
  } // end bindConsultationSectionHandlers

  bindConsultationSectionHandlers();
})();
