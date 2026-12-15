<?php
use App\Core\CSRF;
?>
  <!-- In-Place Appointment Details & Start Consultation Modal (2-Step) -->
  <div id="vet-appt-inspect-modal" class="vet-modal-backdrop" role="dialog" aria-modal="true" aria-labelledby="vet-appt-modal-title" hidden>
    <div class="vet-modal-dialog vet-appt-modal-dialog">
      <div class="vet-modal-header">
        <div class="vet-modal-head-main">
          <button type="button" class="vet-modal-back-btn" id="vet-appt-modal-back" hidden>&larr; Back to Details</button>
          <div id="vet-appt-modal-eyebrow" class="vet-modal-eyebrow">Appointment Details</div>
          <div class="vet-modal-title-row">
            <h2 id="vet-appt-modal-title">Appointment</h2>
            <span id="vet-appt-modal-status" class="vet-status" hidden></span>
          </div>
          <p id="vet-appt-modal-subtitle" class="vet-modal-subtitle"></p>
        </div>
        <button type="button" class="vet-modal-close" data-vet-modal-close aria-label="Close modal">&times;</button>
      </div>

      <div class="vet-modal-body">
        <div id="vet-appt-modal-error" class="vet-modal-alert" role="alert" hidden></div>
        <div id="vet-appt-modal-loading" class="vet-modal-loading" hidden>Loading appointment details...</div>

        <!-- STEP 1: APPOINTMENT DETAILS -->
        <div id="vet-appt-modal-step1" hidden>
          <div id="vet-appt-modal-checkin-bar" style="display:flex;align-items:center;justify-content:space-between;gap:0.75rem;flex-wrap:wrap;padding:0.75rem 0.9rem;margin-bottom:1rem;border-radius:8px;background:#f0f9ff;border:1px solid #bae6fd;" hidden>
            <span style="font-size:0.86rem;color:#0c4a6e;font-weight:600;">Check in patient before starting consultation</span>
            <button type="button" id="vet-appt-modal-checkin-btn" class="vet-btn vet-btn-primary vet-btn-sm">Check In Patient</button>
          </div>
          <div class="vet-modal-section">
            <h3 class="vet-modal-section-title">Owner &amp; Contact</h3>
            <dl id="vet-appt-modal-owner" class="vet-modal-kv-grid"></dl>
          </div>

          <div class="vet-modal-section">
            <h3 class="vet-modal-section-title">Scheduled Clinical Services</h3>
            <div id="vet-appt-modal-services"></div>
          </div>

          <div id="vet-appt-modal-notes-wrap" class="vet-modal-section" hidden>
            <h3 class="vet-modal-section-title">Booking / Intake Notes</h3>
            <div id="vet-appt-modal-notes" class="vet-modal-note-box"></div>
          </div>

          <div class="vet-modal-section" style="margin-bottom:0;">
            <h3 class="vet-modal-section-title">Patients in This Appointment</h3>
            <div id="vet-appt-modal-patients" class="vet-modal-patient-list"></div>
          </div>
        </div>

        <!-- STEP 2: START CONSULTATION (EMPLOYEES INVOLVED) -->
        <form id="vet-appt-modal-step2" method="post" action="" hidden>
          <?= CSRF::field() ?>
          <input type="hidden" name="pet_id" id="vet-start-pet-id" value="">

          <!-- Optional Add Employees Involved (Animated Searchable Multi-Select Combobox) -->
          <div class="vet-modal-section" style="margin-bottom:0;">
            <h3 class="vet-modal-section-title">Add Employees Involved <span class="vet-modal-opt">(Optional)</span></h3>
            <p class="vet-modal-helper">Search and add any currently checked-in clinical team members assisting with this visit. Leave blank if working solo.</p>
            <div id="vet-start-staff-chips" class="vet-staff-chips" hidden></div>
            <div id="vet-start-staff-hidden"></div>
            <div class="vet-staff-combo" id="vet-start-staff-combo">
              <input
                type="text"
                id="vet-start-staff-search"
                class="vet-staff-combo-input"
                placeholder="Search by employee name or ID..."
                autocomplete="off"
                role="combobox"
                aria-autocomplete="list"
                aria-expanded="false"
                aria-controls="vet-start-staff-listbox"
              >
              <div id="vet-start-staff-listbox" class="vet-staff-combo-menu" role="listbox" aria-label="Checked-in clinical staff"></div>
            </div>
          </div>

          <div class="vet-modal-footer">
            <button type="button" class="vet-btn vet-btn-secondary" data-vet-modal-close>Cancel</button>
            <button type="submit" class="vet-btn vet-btn-primary" id="vet-start-confirm-btn">Confirm &amp; Open Chart</button>
          </div>
        </form>
      </div>
    </div>
  </div>

  <script>
  (function () {
    var modal = document.getElementById('vet-appt-inspect-modal');
    if (!modal || modal.dataset.vetModalBound === '1') return;
    modal.dataset.vetModalBound = '1';

    var csrfToken = (modal.querySelector('input[name="csrf_token"]') || {}).value || '';
    var titleEl = document.getElementById('vet-appt-modal-title');
    var eyebrowEl = document.getElementById('vet-appt-modal-eyebrow');
    var statusEl = document.getElementById('vet-appt-modal-status');
    var subtitleEl = document.getElementById('vet-appt-modal-subtitle');
    var errorEl = document.getElementById('vet-appt-modal-error');
    var loadingEl = document.getElementById('vet-appt-modal-loading');
    var step1El = document.getElementById('vet-appt-modal-step1');
    var step2Form = document.getElementById('vet-appt-modal-step2');
    var ownerEl = document.getElementById('vet-appt-modal-owner');
    var servicesEl = document.getElementById('vet-appt-modal-services');
    var notesWrap = document.getElementById('vet-appt-modal-notes-wrap');
    var notesEl = document.getElementById('vet-appt-modal-notes');
    var patientsEl = document.getElementById('vet-appt-modal-patients');
    var backBtn = document.getElementById('vet-appt-modal-back');
    var startPetInput = document.getElementById('vet-start-pet-id');
    var staffChipsEl = document.getElementById('vet-start-staff-chips');
    var staffHiddenEl = document.getElementById('vet-start-staff-hidden');
    var staffComboWrap = document.getElementById('vet-start-staff-combo');
    var staffSearchInput = document.getElementById('vet-start-staff-search');
    var staffListboxEl = document.getElementById('vet-start-staff-listbox');
    var confirmBtn = document.getElementById('vet-start-confirm-btn');

    var currentData = null;
    var selectedStaff = [];
    var comboMatches = [];
    var comboActiveIdx = -1;
    var comboOpen = false;

    function esc(s) {
      var d = document.createElement('div');
      d.textContent = s == null ? '' : String(s);
      return d.innerHTML;
    }

    function showError(msg, openVisit) {
      if (!msg) { errorEl.hidden = true; errorEl.innerHTML = ''; return; }
      var html = esc(msg);
      if (openVisit && openVisit.url) {
        html += ' <a href="' + esc(openVisit.url) + '" style="font-weight:700;text-decoration:underline;margin-left:0.35rem;">Open Active Visit &rarr;</a>';
      }
      errorEl.innerHTML = html;
      errorEl.hidden = false;
    }

    function closeModal() {
      modal.hidden = true;
      document.body.style.overflow = '';
    }

    function resetStep2FormState() {
      step2Form.dataset.submitting = '0';
      if (confirmBtn) {
        confirmBtn.disabled = false;
        confirmBtn.textContent = 'Confirm & Open Chart';
      }
      selectedStaff = [];
      if (staffSearchInput) staffSearchInput.value = '';
      renderSelectedStaffChips();
      closeStaffDropdown();
    }

    function renderStep1(data) {
      showError('');
      step2Form.hidden = true;
      step1El.hidden = false;
      if (backBtn) backBtn.hidden = true;
      eyebrowEl.hidden = false;
      var a = data.appointment;
      eyebrowEl.textContent = 'Appointment #' + a.appointment_id;
      titleEl.textContent = data.patients.length > 0 ? data.patients.map(function (p) { return p.pet_name; }).join(', ') : ('Appointment #' + a.appointment_id);
      statusEl.className = 'vet-status vet-status-appt-' + a.status_slug;
      statusEl.textContent = a.status_name;
      statusEl.hidden = false;
      subtitleEl.textContent = a.formatted_date + ' at ' + a.formatted_time + ' · ' + a.duration_minutes + ' min';

      var checkInBar = document.getElementById('vet-appt-modal-checkin-bar');
      var checkInBtn = document.getElementById('vet-appt-modal-checkin-btn');
      if (checkInBar && checkInBtn) {
        if (data.permissions && data.permissions.can_check_in && data.permissions.check_in_url) {
          checkInBar.hidden = false;
          checkInBtn.disabled = false;
          checkInBtn.textContent = 'Check In Patient';
          checkInBtn.setAttribute('data-checkin-url', data.permissions.check_in_url);
          checkInBtn.setAttribute('data-checkin-appt', String(a.appointment_id));
        } else {
          checkInBar.hidden = true;
        }
      }

      ownerEl.innerHTML =
        '<div><dt>Owner</dt><dd>' + esc(a.owner.name) + '</dd></div>' +
        '<div><dt>Phone</dt><dd class="tabular">' + esc(a.owner.phone) + '</dd></div>' +
        '<div><dt>Email</dt><dd>' + esc(a.owner.email) + '</dd></div>' +
        '<div><dt>Billing</dt><dd>' + esc(a.owner.billing_status) + '</dd></div>';

      if (!a.services || a.services.length === 0) {
        servicesEl.innerHTML = '<p class="vet-muted" style="margin:0;">No specific services itemized on this appointment.</p>';
      } else {
        servicesEl.innerHTML = '<ul class="vet-modal-svc-list">' + a.services.map(function (sv) {
          return '<li><div><strong>' + esc(sv.service_name) + '</strong><span class="vet-modal-svc-meta">' + esc(sv.performer_name) + ' · ' + esc(sv.duration_minutes) + ' min</span></div><span class="vet-status vet-status-' + esc(sv.status_label.toLowerCase()) + '">' + esc(sv.status_label) + '</span></li>';
        }).join('') + '</ul>';
      }

      if (a.clinical_notes_clean) {
        notesEl.textContent = a.clinical_notes_clean;
        notesWrap.hidden = false;
      } else {
        notesWrap.hidden = true;
      }

      if (!data.patients || data.patients.length === 0) {
        patientsEl.innerHTML = '<p class="vet-muted" style="margin:0;">No registered patient linked.</p>';
      } else {
        patientsEl.innerHTML = data.patients.map(function (p) {
          var metaParts = [p.species, p.breed, p.sex, p.age, p.weight_kg].filter(Boolean);
          var actionHtml = '';
          var blockedNoteHtml = '';
          if (p.action) {
            if (p.action.type === 'start_modal_step2') {
              actionHtml = '<button type="button" class="vet-btn vet-btn-primary vet-btn-sm" data-modal-go-step2="' + p.pet_id + '">' + esc(p.action.label) + '</button>';
            } else if (p.action.type === 'claim_walkin_modal_step2') {
              actionHtml = '<button type="button" class="vet-btn vet-btn-primary vet-btn-sm" data-modal-go-walkin-step2="1">' + esc(p.action.label) + '</button>';
            } else if (p.action.type === 'link') {
              actionHtml = '<a href="' + esc(p.action.url) + '" class="vet-btn vet-btn-primary vet-btn-sm">' + esc(p.action.label) + '</a>';
            } else if (p.action.type === 'post') {
              actionHtml = '<form method="post" action="' + esc(p.action.url) + '" style="margin:0;display:inline;"><input type="hidden" name="csrf_token" value="' + esc(csrfToken) + '"><button type="submit" class="vet-btn vet-btn-primary vet-btn-sm">' + esc(p.action.label) + '</button></form>';
            } else if (p.action.type === 'needs_check_in') {
              actionHtml = '<span class="caption muted" style="font-size:0.78rem;">Check in patient first</span>';
            } else if (p.action.type === 'blocked_open_visit') {
              var ov = p.action.open_visit || null;
              if (ov && ov.url) {
                actionHtml = '<a href="' + esc(ov.url) + '" class="vet-btn vet-btn-secondary vet-btn-sm">' + esc(p.action.label || 'Open Active Visit') + '</a>';
              } else {
                actionHtml = '<span class="vet-status vet-status-appt-pending">Active Visit Open</span>';
              }
              blockedNoteHtml = '<div style="margin-top:0.5rem;padding:0.5rem 0.65rem;border-radius:6px;background:#fffbeb;border:1px solid #fde68a;color:#92400e;font-size:0.8rem;line-height:1.45;">' + esc(p.action.message || 'This patient already has an open clinical visit.') + '</div>';
            }
          }
          return '<div class="vet-modal-patient-card" style="flex-wrap:wrap;">' +
            '<div><div class="vet-modal-patient-name">' + esc(p.pet_name) + '</div><div class="vet-modal-patient-meta">' + esc(metaParts.join(' · ')) + '</div></div>' +
            '<div class="vet-modal-patient-actions"><a href="' + esc(p.profile_url) + '" class="vet-btn vet-btn-ghost vet-btn-sm">Profile</a>' + actionHtml + '</div>' +
            (blockedNoteHtml ? '<div style="flex-basis:100%;">' + blockedNoteHtml + '</div>' : '') +
          '</div>';
        }).join('');
      }
    }

    function renderStep2(petId) {
      if (!currentData) return;
      var patient = (currentData.patients || []).find(function (p) { return p.pet_id === petId; }) || (currentData.patients || [])[0];
      if (!patient) return;

      showError('');
      step1El.hidden = true;
      step2Form.hidden = false;
      var a = currentData.appointment;
      if (backBtn) backBtn.hidden = false;
      eyebrowEl.hidden = true;
      statusEl.hidden = true;
      titleEl.textContent = 'Start Consultation';
      var petLabel = patient.pet_name + (patient.species ? ' (' + patient.species + ')' : '');
      subtitleEl.textContent = 'Appt #' + a.appointment_id + ' · ' + petLabel + ' · ' + a.formatted_date + ', ' + a.formatted_time;

      step2Form.action = '/vetclinic/vet/appointments/' + a.appointment_id + '/start-consultation';
      startPetInput.value = String(patient.pet_id);
      resetStep2FormState();
    }

    function renderWalkInStep2(showBack) {
      if (!currentData) return;
      showError('');
      step1El.hidden = true;
      step2Form.hidden = false;
      var a = currentData.appointment;
      if (backBtn) backBtn.hidden = !showBack;
      eyebrowEl.hidden = true;
      statusEl.hidden = true;
      titleEl.textContent = 'Start Consultation';
      var petNames = (currentData.patients || []).map(function (p) {
        return p.pet_name + (p.species ? ' (' + p.species + ')' : '');
      }).join(', ');
      subtitleEl.textContent = 'Walk-in #' + a.appointment_id + (petNames ? ' · ' + petNames : '') + (a.owner && a.owner.name ? ' · ' + a.owner.name : '');

      step2Form.action = '/vet/clinical/walk-ins/' + a.appointment_id + '/claim';
      startPetInput.value = '';
      resetStep2FormState();
    }

    function renderSelectedStaffChips() {
      if (!staffChipsEl || !staffHiddenEl) return;
      if (selectedStaff.length === 0) {
        staffChipsEl.hidden = true;
        staffChipsEl.innerHTML = '';
        staffHiddenEl.innerHTML = '';
        return;
      }
      staffChipsEl.hidden = false;
      staffChipsEl.innerHTML = selectedStaff.map(function (st) {
        return '<span class="vet-staff-chip" data-chip-emp="' + st.employee_id + '">' +
          '<span>' + esc(st.full_name) + ' &middot; ' + esc(st.role_label) + '</span>' +
          '<button type="button" class="vet-staff-chip-remove" data-remove-emp="' + st.employee_id + '" aria-label="Remove ' + esc(st.full_name) + '">&times;</button>' +
        '</span>';
      }).join('');
      staffHiddenEl.innerHTML = selectedStaff.map(function (st) {
        return '<input type="hidden" name="participant_employee_ids[]" value="' + st.employee_id + '">';
      }).join('');
    }

    function renderStaffDropdown() {
      if (!staffListboxEl || !staffSearchInput) return;
      var allStaff = (currentData && currentData.checked_in_staff) ? currentData.checked_in_staff : [];
      var selectedIds = selectedStaff.map(function (s) { return s.employee_id; });
      var q = String(staffSearchInput.value || '').trim().toLowerCase();

      comboMatches = allStaff.filter(function (st) {
        if (selectedIds.indexOf(st.employee_id) !== -1) return false;
        if (q === '') return true;
        var nameMatch = String(st.full_name || '').toLowerCase().indexOf(q) !== -1;
        var codeMatch = String(st.employee_code || '').toLowerCase().indexOf(q) !== -1;
        var idMatch = String(st.employee_id).indexOf(q) !== -1;
        return nameMatch || codeMatch || idMatch;
      });

      if (comboMatches.length === 0) {
        comboActiveIdx = -1;
        var emptyText = allStaff.length === 0
          ? 'No other clinical staff are currently checked in.'
          : 'No matching checked-in staff found';
        staffListboxEl.innerHTML = '<div class="vet-staff-combo-empty">' + esc(emptyText) + '</div>';
      } else {
        if (comboActiveIdx >= comboMatches.length) comboActiveIdx = 0;
        staffListboxEl.innerHTML = comboMatches.map(function (st, idx) {
          var badgeCls = st.role_tier === 'vet' ? 'vet-role-pill--vet' : (st.role_tier === 'nurse' ? 'vet-role-pill--nurse' : 'vet-role-pill--asst');
          var activeCls = idx === comboActiveIdx ? ' is-active' : '';
          return '<button type="button" role="option" class="vet-staff-combo-opt' + activeCls + '" data-select-emp-idx="' + idx + '" aria-selected="' + (idx === comboActiveIdx ? 'true' : 'false') + '">' +
            '<span class="vet-staff-combo-opt-main">' +
              '<span class="vet-staff-combo-opt-name">' + esc(st.full_name) + '</span>' +
              '<span class="vet-staff-combo-opt-id">' + esc(st.employee_code || ('#' + st.employee_id)) + '</span>' +
            '</span>' +
            '<span class="vet-role-pill ' + badgeCls + '">' + esc(st.role_label) + '</span>' +
          '</button>';
        }).join('');
      }
    }

    function openStaffDropdown() {
      if (!staffListboxEl || !staffSearchInput) return;
      renderStaffDropdown();
      comboOpen = true;
      staffListboxEl.classList.add('is-open');
      staffSearchInput.setAttribute('aria-expanded', 'true');
    }

    function closeStaffDropdown() {
      if (!staffListboxEl || !staffSearchInput) return;
      comboOpen = false;
      comboActiveIdx = -1;
      staffListboxEl.classList.remove('is-open');
      staffSearchInput.setAttribute('aria-expanded', 'false');
    }

    function selectStaffOption(idx) {
      var st = comboMatches[idx];
      if (!st) return;
      if (!selectedStaff.some(function (x) { return x.employee_id === st.employee_id; })) {
        selectedStaff.push(st);
      }
      renderSelectedStaffChips();
      if (staffSearchInput) staffSearchInput.value = '';
      renderStaffDropdown();
      if (staffSearchInput) staffSearchInput.focus();
    }

    if (staffSearchInput) {
      staffSearchInput.addEventListener('focus', openStaffDropdown);
      staffSearchInput.addEventListener('input', function () {
        comboActiveIdx = 0;
        openStaffDropdown();
      });
      staffSearchInput.addEventListener('keydown', function (ev) {
        if (ev.key === 'ArrowDown') {
          ev.preventDefault();
          if (!comboOpen) { openStaffDropdown(); return; }
          if (comboMatches.length > 0) {
            comboActiveIdx = (comboActiveIdx + 1) % comboMatches.length;
            renderStaffDropdown();
          }
        } else if (ev.key === 'ArrowUp') {
          ev.preventDefault();
          if (!comboOpen) { openStaffDropdown(); return; }
          if (comboMatches.length > 0) {
            comboActiveIdx = comboActiveIdx <= 0 ? (comboMatches.length - 1) : (comboActiveIdx - 1);
            renderStaffDropdown();
          }
        } else if (ev.key === 'Enter' && comboOpen) {
          ev.preventDefault();
          if (comboActiveIdx >= 0 && comboMatches[comboActiveIdx]) {
            selectStaffOption(comboActiveIdx);
          } else if (comboMatches.length === 1) {
            selectStaffOption(0);
          }
        } else if (ev.key === 'Escape' && comboOpen) {
          ev.preventDefault();
          ev.stopPropagation();
          closeStaffDropdown();
        }
      });
    }

    if (staffListboxEl) {
      staffListboxEl.addEventListener('click', function (ev) {
        var opt = ev.target.closest('[data-select-emp-idx]');
        if (!opt) return;
        var idx = parseInt(opt.getAttribute('data-select-emp-idx') || '-1', 10);
        if (idx >= 0) selectStaffOption(idx);
      });
    }

    if (staffChipsEl) {
      staffChipsEl.addEventListener('click', function (ev) {
        var rm = ev.target.closest('[data-remove-emp]');
        if (!rm) return;
        var empId = parseInt(rm.getAttribute('data-remove-emp') || '0', 10);
        selectedStaff = selectedStaff.filter(function (x) { return x.employee_id !== empId; });
        renderSelectedStaffChips();
        if (comboOpen) renderStaffDropdown();
      });
    }

    document.addEventListener('click', function (ev) {
      if (comboOpen && staffComboWrap && !staffComboWrap.contains(ev.target)) {
        closeStaffDropdown();
      }
      var startTrigger = ev.target.closest('[data-vet-start-modal]');
      if (startTrigger) {
        ev.preventDefault();
        var apptId = parseInt(startTrigger.getAttribute('data-appt-id') || '0', 10);
        var petId = parseInt(startTrigger.getAttribute('data-pet-id') || '0', 10);
        if (apptId > 0) {
          window.VetApptModal.open(apptId, petId > 0 ? petId : 0);
        }
        return;
      }
      var walkInTrigger = ev.target.closest('[data-vet-claim-walkin-modal]');
      if (walkInTrigger) {
        ev.preventDefault();
        var wApptId = parseInt(walkInTrigger.getAttribute('data-appt-id') || '0', 10);
        if (wApptId > 0) {
          window.VetApptModal.openWalkIn(wApptId);
        }
      }
    });

    patientsEl.addEventListener('click', function (ev) {
      var btn = ev.target.closest('[data-modal-go-step2]');
      if (btn) {
        var pid = parseInt(btn.getAttribute('data-modal-go-step2') || '0', 10);
        renderStep2(pid);
        return;
      }
      var wiBtn = ev.target.closest('[data-modal-go-walkin-step2]');
      if (wiBtn) {
        renderWalkInStep2(true);
      }
    });

    var checkInBtnEl = document.getElementById('vet-appt-modal-checkin-btn');
    if (checkInBtnEl) {
      checkInBtnEl.addEventListener('click', function () {
        var url = checkInBtnEl.getAttribute('data-checkin-url') || '';
        var apptId = parseInt(checkInBtnEl.getAttribute('data-checkin-appt') || '0', 10);
        if (!url || !apptId) return;
        checkInBtnEl.disabled = true;
        checkInBtnEl.textContent = 'Checking in...';
        showError('');
        var fd = new FormData();
        fd.append('csrf_token', csrfToken);
        fetch(url, {
          method: 'POST',
          headers: { 'X-Requested-With': 'XMLHttpRequest', 'Accept': 'application/json' },
          body: fd
        })
          .then(function (r) { return r.json().then(function (j) { return { ok: r.ok, body: j }; }); })
          .then(function (res) {
            if (!res.ok || !res.body || !res.body.ok) {
              checkInBtnEl.disabled = false;
              checkInBtnEl.textContent = 'Check In Patient';
              showError((res.body && res.body.error) ? res.body.error : 'Could not check in appointment.');
              return;
            }
            window.VetApptModal.open(apptId, 0);
          })
          .catch(function () {
            checkInBtnEl.disabled = false;
            checkInBtnEl.textContent = 'Check In Patient';
            showError('Network error while checking in appointment.');
          });
      });
    }

    if (backBtn) {
      backBtn.addEventListener('click', function () {
        if (currentData) renderStep1(currentData);
      });
    }

    step2Form.addEventListener('submit', function (ev) {
      ev.preventDefault();
      if (step2Form.dataset.submitting === '1') return;
      step2Form.dataset.submitting = '1';
      confirmBtn.disabled = true;
      confirmBtn.textContent = 'Opening Chart...';
      showError('');

      fetch(step2Form.action, {
        method: 'POST',
        body: new FormData(step2Form),
        credentials: 'same-origin',
        headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' }
      })
        .then(function (resp) {
          return resp.json().catch(function () { return { ok: false, error: 'Unexpected server response.' }; });
        })
        .then(function (res) {
          if (!res || !res.ok || !res.redirect_url) {
            showError((res && res.error) ? res.error : 'Could not start consultation.', res && res.open_visit ? res.open_visit : null);
            step2Form.dataset.submitting = '0';
            confirmBtn.disabled = false;
            confirmBtn.textContent = 'Confirm & Open Chart';
            return;
          }
          window.location.href = res.redirect_url;
        })
        .catch(function () {
          showError('Network error while starting consultation. Please try again.');
          step2Form.dataset.submitting = '0';
          confirmBtn.disabled = false;
          confirmBtn.textContent = 'Confirm & Open Chart';
        });
    });

    modal.querySelectorAll('[data-vet-modal-close]').forEach(function (b) {
      b.addEventListener('click', closeModal);
    });
    modal.addEventListener('click', function (ev) {
      if (ev.target === modal) closeModal();
    });
    document.addEventListener('keydown', function (ev) {
      if (ev.key === 'Escape' && !modal.hidden) closeModal();
    });

    function fetchModalData(apptId, onLoaded) {
      currentData = null;
      showError('');
      step1El.hidden = true;
      step2Form.hidden = true;
      statusEl.hidden = true;
      if (backBtn) backBtn.hidden = true;
      eyebrowEl.hidden = false;
      eyebrowEl.textContent = 'Appointment #' + apptId;
      titleEl.textContent = 'Loading...';
      subtitleEl.textContent = '';
      loadingEl.hidden = false;
      modal.hidden = false;
      document.body.style.overflow = 'hidden';

      fetch('/vetclinic/vet/appointments/' + apptId + '/modal-data', {
        method: 'GET',
        credentials: 'same-origin',
        headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' }
      })
        .then(function (resp) { return resp.json(); })
        .then(function (data) {
          loadingEl.hidden = true;
          if (!data || !data.ok) {
            showError((data && data.error) ? data.error : 'Could not load appointment details.');
            return;
          }
          currentData = data;
          onLoaded(data);
        })
        .catch(function () {
          loadingEl.hidden = true;
          showError('Failed to load appointment details.');
        });
    }

    window.VetApptModal = {
      open: function (apptId, directStep2PetId) {
        fetchModalData(apptId, function (data) {
          if (directStep2PetId && data.permissions && data.permissions.can_start_scheduled) {
            renderStep2(directStep2PetId);
          } else {
            renderStep1(data);
          }
        });
      },
      openWalkIn: function (apptId) {
        fetchModalData(apptId, function (data) {
          if (data.permissions && data.permissions.can_claim_walkin) {
            renderWalkInStep2(false);
          } else {
            renderStep1(data);
          }
        });
      }
    };
  })();
  </script>
