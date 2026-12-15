(function () {
  'use strict';

  var reducedMotion = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
  var emailPattern = /^[^\s@]+@[^\s@]+\.[^\s@]{2,}$/;
  var usernamePattern = /^[a-zA-Z0-9_.]{3,60}$/;
  var phonePattern = /^[0-9+()\-\s]{6,30}$/;

  function animateStageIn(el, focusSelector) {
    if (!el) return;
    var wasHidden = el.hasAttribute('hidden');
    el.removeAttribute('hidden');
    if (wasHidden && !reducedMotion && typeof el.animate === 'function') {
      el.animate(
        [
          { opacity: 0, transform: 'translateY(-8px) scale(0.98)' },
          { opacity: 1, transform: 'translateY(0) scale(1)' }
        ],
        {
          duration: 220,
          easing: 'cubic-bezier(0.23, 1, 0.32, 1)',
          fill: 'both'
        }
      );
    }
    if (focusSelector) {
      var target = el.querySelector(focusSelector);
      if (target) {
        setTimeout(function () { target.focus(); }, 50);
      }
    }
  }

  function animateTextSwap(el, nextText) {
    if (!el) return;
    if (el.textContent === nextText) return;
    if (!reducedMotion) {
      el.classList.add('is-blur-swapping');
      setTimeout(function () {
        el.classList.remove('is-blur-swapping');
      }, 140);
    }
    el.textContent = nextText;
  }

  function showErrorSmooth(errEl, message) {
    if (!errEl) return;
    errEl.textContent = message;
    var wasHidden = errEl.hasAttribute('hidden');
    errEl.removeAttribute('hidden');
    if (wasHidden && !reducedMotion && typeof errEl.animate === 'function') {
      errEl.animate(
        [
          { opacity: 0, transform: 'translateY(-4px)' },
          { opacity: 1, transform: 'translateY(0)' }
        ],
        {
          duration: 180,
          easing: 'cubic-bezier(0.23, 1, 0.32, 1)',
          fill: 'both'
        }
      );
    }
  }

  function updateStepTracker(container, currentStage) {
    if (!container) return;
    var chips = container.querySelectorAll('[data-step-chip]');
    chips.forEach(function (chip) {
      var step = parseInt(chip.getAttribute('data-step-chip'), 10);
      chip.classList.remove('is-active', 'is-done');
      if (step < currentStage) {
        chip.classList.add('is-done');
      } else if (step === currentStage) {
        chip.classList.add('is-active');
      }
    });
  }

  // ---- Password Visibility Toggles with Blur-Masked State Swap --------
  document.querySelectorAll('[data-pw-toggle]').forEach(function (btn) {
    btn.addEventListener('click', function () {
      var targetId = btn.getAttribute('data-pw-toggle');
      var input = document.getElementById(targetId);
      if (!input) return;
      var showing = input.type === 'text';
      if (!reducedMotion) {
        input.classList.add('is-blur-swapping');
        setTimeout(function () {
          input.classList.remove('is-blur-swapping');
        }, 140);
      }
      input.type = showing ? 'password' : 'text';
      btn.setAttribute('aria-pressed', showing ? 'false' : 'true');
      btn.setAttribute('aria-label', (showing ? 'Show ' : 'Hide ') + (input.name === 'password_confirm' ? 'confirmation password' : 'password'));
    });
  });

  // ---- Sign-In: Email-First (Strictly via Continue Action) ------------
  var loginForm = document.querySelector('[data-progressive-login]');
  if (loginForm) {
    var emailInput = loginForm.querySelector('#email');
    var emailError = loginForm.querySelector('[data-email-error]');
    var continueWrap = loginForm.querySelector('[data-login-continue-wrap]');
    var continueBtn = loginForm.querySelector('[data-login-continue]');
    var editEmailBtn = loginForm.querySelector('[data-login-edit-email]');
    var passwordStage = loginForm.querySelector('#login-stage-password');

    function validateAndUnlockLogin() {
      var val = (emailInput.value || '').trim();
      var isValidIdentifier = val.indexOf('@') !== -1 ? emailPattern.test(val) : usernamePattern.test(val);
      if (!isValidIdentifier) {
        showErrorSmooth(emailError, 'Enter a valid email address (for example name@example.com) or username.');
        emailInput.focus();
        return false;
      }
      if (emailError) {
        emailError.setAttribute('hidden', 'hidden');
      }
      if (continueWrap) {
        continueWrap.setAttribute('hidden', 'hidden');
      }
      if (editEmailBtn) {
        editEmailBtn.removeAttribute('hidden');
      }
      animateStageIn(passwordStage, '#password');
      updateStepTracker(loginForm.closest('.auth-card') || loginForm, 2);
      return true;
    }

    if (continueBtn) {
      continueBtn.addEventListener('click', function () {
        validateAndUnlockLogin();
      });
    }

    if (editEmailBtn) {
      editEmailBtn.addEventListener('click', function () {
        if (passwordStage) passwordStage.setAttribute('hidden', 'hidden');
        if (continueWrap) animateStageIn(continueWrap);
        editEmailBtn.setAttribute('hidden', 'hidden');
        updateStepTracker(loginForm.closest('.auth-card') || loginForm, 1);
        emailInput.focus();
      });
    }

    if (emailInput) {
      emailInput.addEventListener('input', function () {
        if (emailError && !emailError.hasAttribute('hidden')) {
          emailError.setAttribute('hidden', 'hidden');
        }
      });

      emailInput.addEventListener('keydown', function (ev) {
        if (ev.key === 'Enter' && passwordStage && passwordStage.hasAttribute('hidden')) {
          ev.preventDefault();
          validateAndUnlockLogin();
        }
      });
    }

    loginForm.addEventListener('submit', function (ev) {
      if (passwordStage && passwordStage.hasAttribute('hidden')) {
        ev.preventDefault();
        validateAndUnlockLogin();
      }
    });
  }

  // ---- Registration: 4-Step Progressive Disclosure --------------------
  var regForm = document.querySelector('[data-progressive-register]');
  if (regForm) {
    var regCard = regForm.closest('.auth-card') || regForm;

    // Step 1: Full Name
    var stage1 = regForm.querySelector('#reg-stage-1');
    var firstName = regForm.querySelector('#first_name');
    var middleName = regForm.querySelector('#middle_name');
    var lastName = regForm.querySelector('#last_name');
    var regNameError = regForm.querySelector('[data-reg-name-error]');
    var step1Actions = regForm.querySelector('[data-reg-step1-actions]');
    var unlock2Btn = regForm.querySelector('[data-reg-unlock-2]');

    // Step 2: Additional Details
    var stage2 = regForm.querySelector('#reg-stage-2');
    var phoneInput = regForm.querySelector('#phone');
    var regPhoneError = regForm.querySelector('[data-reg-phone-error]');
    var addressInput = regForm.querySelector('#address_line1');
    var cityInput = regForm.querySelector('#city');
    var provinceInput = regForm.querySelector('#province');
    var postalCodeInput = regForm.querySelector('#postal_code');
    var regPostalError = regForm.querySelector('[data-reg-postal-error]');
    var step2Actions = regForm.querySelector('[data-reg-step2-actions]');
    var unlock3Btn = regForm.querySelector('[data-reg-unlock-3]');

    // Step 3: Set and Verify Email
    var stage3 = regForm.querySelector('#reg-stage-3');
    var regEmail = regForm.querySelector('#email');
    var regEmailError = regForm.querySelector('[data-reg-email-error]');
    var sendOtpBtn = regForm.querySelector('[data-send-otp-btn]');
    var otpSection = regForm.querySelector('[data-otp-section]');
    var otpBoxes = regForm.querySelectorAll('[data-otp-box]');
    var hiddenOtpInput = regForm.querySelector('#email_otp');
    var otpFeedback = regForm.querySelector('[data-otp-feedback]');
    var step3Actions = regForm.querySelector('[data-reg-step3-actions]');
    var unlock4Btn = regForm.querySelector('[data-reg-unlock-4]');

    // Step 4: Set Password
    var stage4 = regForm.querySelector('#reg-stage-4');
    var pwInput = regForm.querySelector('#password');
    var pwConfirmInput = regForm.querySelector('#password_confirm');
    var ruleLength = regForm.querySelector('[data-pw-rule="length"]');
    var ruleMatch = regForm.querySelector('[data-pw-rule="match"]');
    var ruleMatchText = regForm.querySelector('[data-pw-match-text]');
    var submitBtn = regForm.querySelector('#reg-submit-btn');

    // Email verification state (Step 4 is strictly inaccessible until verification succeeds)
    var csrfInput = regForm.querySelector('input[name="csrf_token"]');
    var isEmailVerified = stage4 && !stage4.hasAttribute('hidden');
    var isSendingOtp = false;
    var isVerifyingOtp = false;
    var otpSentForEmail = '';
    var cooldownTimerId = null;
    var cooldownRemaining = 0;

    if (!isEmailVerified && otpSection) {
      otpSection.setAttribute('hidden', 'hidden');
    }

    function getCsrfToken() {
      return csrfInput ? (csrfInput.value || '') : '';
    }

    function updateCsrfToken(data) {
      if (data && typeof data.csrf_token === 'string' && data.csrf_token !== '' && csrfInput) {
        csrfInput.value = data.csrf_token;
      }
    }

    function postFormJson(url, params) {
      return fetch(url, {
        method: 'POST',
        headers: {
          'Content-Type': 'application/x-www-form-urlencoded',
          'Accept': 'application/json',
          'X-Requested-With': 'XMLHttpRequest'
        },
        body: params.toString()
      }).then(function (resp) {
        return resp.json().catch(function () {
          return { ok: false, status: resp.status, error: 'Unexpected server response. Please try again.' };
        }).then(function (data) {
          if (typeof data.status !== 'number') {
            data.status = resp.status;
          }
          updateCsrfToken(data);
          return data;
        });
      });
    }

    function stopResendCooldown() {
      if (cooldownTimerId !== null) {
        clearInterval(cooldownTimerId);
        cooldownTimerId = null;
      }
      cooldownRemaining = 0;
      if (sendOtpBtn && !isSendingOtp) {
        sendOtpBtn.removeAttribute('disabled');
        sendOtpBtn.textContent = otpSentForEmail !== '' ? 'Resend Code' : 'Send Verification Code';
      }
    }

    function startResendCooldown(seconds) {
      stopResendCooldown();
      cooldownRemaining = Math.max(1, parseInt(seconds, 10) || 60);
      if (sendOtpBtn) {
        sendOtpBtn.setAttribute('disabled', 'disabled');
        sendOtpBtn.textContent = 'Resend (' + cooldownRemaining + 's)';
      }
      cooldownTimerId = setInterval(function () {
        cooldownRemaining -= 1;
        if (cooldownRemaining <= 0) {
          stopResendCooldown();
        } else if (sendOtpBtn) {
          sendOtpBtn.textContent = 'Resend (' + cooldownRemaining + 's)';
        }
      }, 1000);
    }

    function stageHasVisibleError(stageEl) {
      if (!stageEl) return false;
      var errs = stageEl.querySelectorAll('.field-error');
      for (var i = 0; i < errs.length; i++) {
        if (!errs[i].hasAttribute('hidden') && (errs[i].textContent || '').trim() !== '') {
          return true;
        }
      }
      return false;
    }

    function setMobileStageCollapsed(stageEl, editBtn, collapsed) {
      if (!stageEl) return;
      stageEl.classList.toggle('is-mobile-collapsed', collapsed);
      if (editBtn) {
        editBtn.setAttribute('aria-expanded', collapsed ? 'false' : 'true');
        editBtn.textContent = collapsed ? 'Edit' : 'Done';
      }
    }

    function syncMobileRegisterStages(activeStageNum) {
      var stages = [stage1, stage2, stage3, stage4];
      stages.forEach(function (stEl, idx) {
        var stepNum = idx + 1;
        if (!stEl) return;
        var editBtn = regForm.querySelector('[data-stage-edit="' + stepNum + '"]');
        if (stepNum < activeStageNum) {
          if (editBtn) editBtn.removeAttribute('hidden');
          setMobileStageCollapsed(stEl, editBtn, !stageHasVisibleError(stEl));
        } else {
          if (editBtn) editBtn.setAttribute('hidden', 'hidden');
          setMobileStageCollapsed(stEl, editBtn, false);
        }
      });
    }

    regForm.querySelectorAll('[data-stage-edit]').forEach(function (btn) {
      btn.addEventListener('click', function () {
        var stepNum = btn.getAttribute('data-stage-edit');
        var stEl = regForm.querySelector('[data-progressive-stage="' + stepNum + '"]');
        if (!stEl) return;
        var willCollapse = !stEl.classList.contains('is-mobile-collapsed');
        setMobileStageCollapsed(stEl, btn, willCollapse);
      });
    });

    // Initialize mobile collapse state if PHP rendered at a later stage (e.g., server validation error reload)
    var initialActiveStage = 1;
    if (stage4 && !stage4.hasAttribute('hidden')) initialActiveStage = 4;
    else if (stage3 && !stage3.hasAttribute('hidden')) initialActiveStage = 3;
    else if (stage2 && !stage2.hasAttribute('hidden')) initialActiveStage = 2;
    if (initialActiveStage > 1) {
      syncMobileRegisterStages(initialActiveStage);
    }

    function unlockStep4Ui() {
      if (step3Actions) step3Actions.setAttribute('hidden', 'hidden');
      syncMobileRegisterStages(4);
      animateStageIn(stage4, '#password');
      updateStepTracker(regCard, 4);
      evaluatePasswordState();
    }

    function showOtpFeedback(msg, type) {
      if (!otpFeedback) return;
      otpFeedback.textContent = msg;
      otpFeedback.className = 'otp-feedback-msg is-' + type;
      otpFeedback.removeAttribute('hidden');
    }

    function getEnteredOtp() {
      var code = '';
      otpBoxes.forEach(function (b) {
        code += (b.value || '').trim();
      });
      return code;
    }

    function clearOtpBoxes() {
      otpBoxes.forEach(function (b) {
        b.value = '';
        b.classList.remove('is-filled', 'is-invalid');
        b.removeAttribute('disabled');
      });
      if (hiddenOtpInput) hiddenOtpInput.value = '';
    }

    function proceedToStep2() {
      var fn = (firstName ? firstName.value : '').trim();
      var ln = (lastName ? lastName.value : '').trim();
      if (fn.length < 1 || ln.length < 1) {
        showErrorSmooth(regNameError, 'Please enter both your first name and last name to continue.');
        if (fn.length < 1) {
          if (firstName) firstName.focus();
        } else {
          if (lastName) lastName.focus();
        }
        return false;
      }
      if (regNameError) regNameError.setAttribute('hidden', 'hidden');
      if (step1Actions) step1Actions.setAttribute('hidden', 'hidden');
      syncMobileRegisterStages(2);
      animateStageIn(stage2, '#phone');
      updateStepTracker(regCard, 2);
      return true;
    }

    function proceedToStep3() {
      var ph = (phoneInput ? phoneInput.value : '').trim();
      if (ph !== '' && !phonePattern.test(ph)) {
        showErrorSmooth(regPhoneError, 'Please enter a valid phone number (6–30 digits) or leave optional.');
        phoneInput.focus();
        return false;
      }
      var pc = (postalCodeInput ? postalCodeInput.value : '').trim();
      if (pc !== '' && !/^[0-9]{4}$/.test(pc)) {
        showErrorSmooth(regPostalError, 'Postal code must accept exactly four numeric digits.');
        postalCodeInput.focus();
        return false;
      }
      if (regPhoneError) regPhoneError.setAttribute('hidden', 'hidden');
      if (regPostalError) regPostalError.setAttribute('hidden', 'hidden');
      if (step2Actions) step2Actions.setAttribute('hidden', 'hidden');
      syncMobileRegisterStages(3);
      animateStageIn(stage3, '#email');
      updateStepTracker(regCard, 3);
      return true;
    }

    function handleSendOtp() {
      var emailVal = (regEmail ? regEmail.value : '').trim();
      if (!emailPattern.test(emailVal)) {
        showErrorSmooth(regEmailError, 'Enter a valid email address, for example name@example.com.');
        if (regEmail) regEmail.focus();
        return;
      }
      if (regEmailError) regEmailError.setAttribute('hidden', 'hidden');
      if (isSendingOtp || isVerifyingOtp || cooldownRemaining > 0) return;

      var isResend = otpSentForEmail !== '' && otpSentForEmail === emailVal;
      var endpoint = isResend ? '/register/otp/resend' : '/register/otp/send';
      var params = new URLSearchParams();
      params.append('csrf_token', getCsrfToken());

      if (!isResend) {
        params.append('first_name', firstName ? firstName.value.trim() : '');
        params.append('middle_name', middleName ? middleName.value.trim() : '');
        params.append('last_name', lastName ? lastName.value.trim() : '');
        params.append('phone', phoneInput ? phoneInput.value.trim() : '');
        params.append('address_line1', addressInput ? addressInput.value.trim() : '');
        params.append('city', cityInput ? cityInput.value.trim() : '');
        params.append('province', provinceInput ? provinceInput.value.trim() : '');
        params.append('postal_code', postalCodeInput ? postalCodeInput.value.trim() : '');
        params.append('email', emailVal);
      }

      isSendingOtp = true;
      if (sendOtpBtn) {
        sendOtpBtn.setAttribute('disabled', 'disabled');
        sendOtpBtn.textContent = isResend ? 'Resending...' : 'Sending...';
      }
      if (otpSection && !otpSection.hasAttribute('hidden')) {
        showOtpFeedback('Sending verification code...', 'info');
      }

      postFormJson(endpoint, params)
        .then(function (data) {
          isSendingOtp = false;
          if (data && data.ok) {
            otpSentForEmail = emailVal;
            if (data.already_verified) {
              isEmailVerified = true;
              stopResendCooldown();
              if (otpSection) otpSection.removeAttribute('hidden');
              showOtpFeedback(data.message || 'Email is already verified.', 'info');
              unlockStep4Ui();
              return;
            }
            if (otpSection) otpSection.removeAttribute('hidden');
            clearOtpBoxes();
            showOtpFeedback(data.message || 'A 6-digit verification code has been sent to your email.', 'info');
            startResendCooldown(60);
            if (otpBoxes.length > 0) {
              otpBoxes[0].focus();
            }
            return;
          }

          var errMsg = (data && data.error) ? data.error : 'Unable to send verification code. Please try again.';
          if (data && data.errors && typeof data.errors === 'object') {
            if (data.errors.email) errMsg = data.errors.email;
            else if (data.errors.first_name) errMsg = data.errors.first_name;
            else if (data.errors.last_name) errMsg = data.errors.last_name;
            else if (data.errors.phone) errMsg = data.errors.phone;
            else if (data.errors.postal_code) errMsg = data.errors.postal_code;
          }

          if (data && typeof data.retry_after === 'number' && data.retry_after > 0) {
            if (otpSection) otpSection.removeAttribute('hidden');
            startResendCooldown(data.retry_after);
          } else if (sendOtpBtn) {
            sendOtpBtn.removeAttribute('disabled');
            sendOtpBtn.textContent = isResend ? 'Resend Code' : 'Send Verification Code';
          }

          if (otpSection && !otpSection.hasAttribute('hidden')) {
            showOtpFeedback(errMsg, 'error');
          } else {
            showErrorSmooth(regEmailError, errMsg);
          }
        })
        .catch(function () {
          isSendingOtp = false;
          if (sendOtpBtn) {
            sendOtpBtn.removeAttribute('disabled');
            sendOtpBtn.textContent = isResend ? 'Resend Code' : 'Send Verification Code';
          }
          var netErr = 'Network error while sending verification code. Please try again.';
          if (otpSection && !otpSection.hasAttribute('hidden')) {
            showOtpFeedback(netErr, 'error');
          } else {
            showErrorSmooth(regEmailError, netErr);
          }
        });
    }

    function proceedToStep4() {
      var emailVal = (regEmail ? regEmail.value : '').trim();
      if (!emailPattern.test(emailVal)) {
        showErrorSmooth(regEmailError, 'Enter a valid email address, for example name@example.com.');
        if (regEmail) regEmail.focus();
        return false;
      }
      if (regEmailError) regEmailError.setAttribute('hidden', 'hidden');

      if (isEmailVerified) {
        unlockStep4Ui();
        return true;
      }

      if (otpSentForEmail === '' || otpSentForEmail !== emailVal) {
        showErrorSmooth(regEmailError, 'Please click Send Verification Code to verify your email address.');
        if (sendOtpBtn) sendOtpBtn.focus();
        return false;
      }

      var code = getEnteredOtp();
      if (code.length < 6) {
        showOtpFeedback('Please enter all 6 digits of the verification code.', 'error');
        var firstEmpty = null;
        otpBoxes.forEach(function (b) {
          if (!b.value) {
            b.classList.add('is-invalid');
            if (!firstEmpty) firstEmpty = b;
          }
        });
        if (firstEmpty) firstEmpty.focus();
        return false;
      }

      if (isVerifyingOtp || isSendingOtp) return false;
      isVerifyingOtp = true;
      if (unlock4Btn) {
        unlock4Btn.setAttribute('disabled', 'disabled');
        unlock4Btn.textContent = 'Verifying...';
      }

      var verifyParams = new URLSearchParams();
      verifyParams.append('csrf_token', getCsrfToken());
      verifyParams.append('otp', code);

      postFormJson('/register/otp/verify', verifyParams)
        .then(function (data) {
          isVerifyingOtp = false;
          if (unlock4Btn) {
            unlock4Btn.removeAttribute('disabled');
            unlock4Btn.textContent = 'Continue';
          }

          if (data && data.ok) {
            isEmailVerified = true;
            stopResendCooldown();
            otpBoxes.forEach(function (b) {
              b.classList.remove('is-invalid');
            });
            showOtpFeedback(data.message || 'Email verified successfully.', 'info');
            unlockStep4Ui();
            return;
          }

          otpBoxes.forEach(function (b) {
            b.classList.add('is-invalid');
          });
          var errMsg = (data && data.error) ? data.error : 'Verification failed. Please check the code and try again.';
          showOtpFeedback(errMsg, 'error');
          if (data && (data.invalidated || data.expired)) {
            clearOtpBoxes();
            if (sendOtpBtn && cooldownRemaining <= 0) {
              sendOtpBtn.focus();
            }
          } else if (otpBoxes.length > 0) {
            otpBoxes[0].focus();
          }
        })
        .catch(function () {
          isVerifyingOtp = false;
          if (unlock4Btn) {
            unlock4Btn.removeAttribute('disabled');
            unlock4Btn.textContent = 'Continue';
          }
          showOtpFeedback('Network error while verifying code. Please try again.', 'error');
        });

      return false;
    }

    function evaluatePasswordState() {
      if (!pwInput || !pwConfirmInput) return;
      var pw = pwInput.value || '';
      var cf = pwConfirmInput.value || '';
      var lengthOk = pw.length >= 10;
      var matchOk = pw.length > 0 && cf.length > 0 && pw === cf;
      var mismatch = cf.length > 0 && pw !== cf;

      if (ruleLength) {
        ruleLength.classList.toggle('is-met', lengthOk);
        var lenIcon = ruleLength.querySelector('.pw-rule-icon');
        if (lenIcon) lenIcon.textContent = lengthOk ? '✓' : '•';
      }

      if (ruleMatch && ruleMatchText) {
        ruleMatch.classList.remove('is-met', 'is-mismatch');
        var matchIcon = ruleMatch.querySelector('.pw-rule-icon');
        if (matchOk) {
          ruleMatch.classList.add('is-met');
          animateTextSwap(ruleMatchText, 'Passwords match');
          if (matchIcon) matchIcon.textContent = '✓';
        } else if (mismatch) {
          ruleMatch.classList.add('is-mismatch');
          animateTextSwap(ruleMatchText, 'Passwords do not match');
          if (matchIcon) matchIcon.textContent = '!';
        } else {
          animateTextSwap(ruleMatchText, 'Both passwords must match');
          if (matchIcon) matchIcon.textContent = '•';
        }
      }

      if (submitBtn) {
        if (lengthOk && matchOk) {
          submitBtn.removeAttribute('disabled');
        } else {
          submitBtn.setAttribute('disabled', 'disabled');
        }
      }
    }

    // Step 1 event listeners
    if (unlock2Btn) {
      unlock2Btn.addEventListener('click', proceedToStep2);
    }
    [firstName, middleName, lastName].forEach(function (inp) {
      if (!inp) return;
      inp.addEventListener('input', function () {
        if (regNameError && !regNameError.hasAttribute('hidden')) {
          regNameError.setAttribute('hidden', 'hidden');
        }
      });
      inp.addEventListener('keydown', function (ev) {
        if (ev.key === 'Enter' && stage2 && stage2.hasAttribute('hidden')) {
          ev.preventDefault();
          proceedToStep2();
        }
      });
    });

    // Step 2 event listeners
    if (unlock3Btn) {
      unlock3Btn.addEventListener('click', proceedToStep3);
    }
    if (postalCodeInput) {
      postalCodeInput.addEventListener('input', function () {
        // Enforce exactly numeric digits; reject letters, spaces, and special characters
        this.value = this.value.replace(/[^0-9]/g, '').slice(0, 4);
        if (regPostalError && !regPostalError.hasAttribute('hidden')) {
          regPostalError.setAttribute('hidden', 'hidden');
        }
      });
    }
    if (phoneInput) {
      phoneInput.addEventListener('input', function () {
        if (regPhoneError && !regPhoneError.hasAttribute('hidden')) {
          regPhoneError.setAttribute('hidden', 'hidden');
        }
      });
    }
    [phoneInput, addressInput, cityInput, provinceInput, postalCodeInput].forEach(function (inp) {
      if (!inp) return;
      inp.addEventListener('keydown', function (ev) {
        if (ev.key === 'Enter' && stage3 && stage3.hasAttribute('hidden')) {
          ev.preventDefault();
          proceedToStep3();
        }
      });
    });

    // Step 3 event listeners
    if (sendOtpBtn) {
      sendOtpBtn.addEventListener('click', handleSendOtp);
    }
    if (unlock4Btn) {
      unlock4Btn.addEventListener('click', proceedToStep4);
    }
    if (regEmail) {
      regEmail.addEventListener('input', function () {
        if (regEmailError && !regEmailError.hasAttribute('hidden')) {
          regEmailError.setAttribute('hidden', 'hidden');
        }
        var currentEmail = (regEmail.value || '').trim();
        if (otpSentForEmail !== '' && currentEmail !== otpSentForEmail) {
          otpSentForEmail = '';
          stopResendCooldown();
          clearOtpBoxes();
          if (otpSection) otpSection.setAttribute('hidden', 'hidden');
        }
        if (isEmailVerified) {
          isEmailVerified = false;
          otpSentForEmail = '';
          stopResendCooldown();
          clearOtpBoxes();
          if (otpSection) otpSection.setAttribute('hidden', 'hidden');
          if (stage4) stage4.setAttribute('hidden', 'hidden');
          if (step3Actions) step3Actions.removeAttribute('hidden');
          syncMobileRegisterStages(3);
          updateStepTracker(regCard, 3);
        }
      });
      regEmail.addEventListener('keydown', function (ev) {
        if (ev.key === 'Enter') {
          ev.preventDefault();
          handleSendOtp();
        }
      });
    }

    // 6 OTP boxes: numeric input, auto-advance, backspace navigation, paste complete code
    otpBoxes.forEach(function (box, idx) {
      box.addEventListener('focus', function () {
        box.select();
      });

      box.addEventListener('input', function () {
        var raw = (box.value || '').replace(/\D/g, '');
        if (raw.length > 0) {
          box.value = raw.charAt(raw.length - 1);
          box.classList.add('is-filled');
          box.classList.remove('is-invalid');
          if (idx < otpBoxes.length - 1) {
            otpBoxes[idx + 1].focus();
            otpBoxes[idx + 1].select();
          }
        } else {
          box.value = '';
          box.classList.remove('is-filled');
        }
        if (hiddenOtpInput) hiddenOtpInput.value = getEnteredOtp();
        if (otpFeedback && !otpFeedback.hasAttribute('hidden')) {
          otpFeedback.setAttribute('hidden', 'hidden');
        }
      });

      box.addEventListener('keydown', function (e) {
        if (e.key === 'Backspace') {
          if (!box.value && idx > 0) {
            e.preventDefault();
            var prevBox = otpBoxes[idx - 1];
            prevBox.focus();
            prevBox.value = '';
            prevBox.classList.remove('is-filled');
            if (hiddenOtpInput) hiddenOtpInput.value = getEnteredOtp();
          } else {
            box.value = '';
            box.classList.remove('is-filled');
            if (hiddenOtpInput) hiddenOtpInput.value = getEnteredOtp();
          }
        } else if (e.key === 'ArrowLeft' && idx > 0) {
          e.preventDefault();
          otpBoxes[idx - 1].focus();
          otpBoxes[idx - 1].select();
        } else if (e.key === 'ArrowRight' && idx < otpBoxes.length - 1) {
          e.preventDefault();
          otpBoxes[idx + 1].focus();
          otpBoxes[idx + 1].select();
        } else if (e.key === 'Enter') {
          e.preventDefault();
          proceedToStep4();
        }
      });

      box.addEventListener('paste', function (e) {
        e.preventDefault();
        var clipboard = e.clipboardData || window.clipboardData;
        var text = clipboard ? clipboard.getData('text') : '';
        var digits = (text || '').replace(/\D/g, '').slice(0, 6);
        if (!digits) return;

        var start = digits.length === 6 ? 0 : idx;
        for (var i = 0; i < digits.length && (start + i) < otpBoxes.length; i++) {
          var targetBox = otpBoxes[start + i];
          targetBox.value = digits[i];
          targetBox.classList.add('is-filled');
          targetBox.classList.remove('is-invalid');
        }
        if (hiddenOtpInput) hiddenOtpInput.value = getEnteredOtp();
        if (otpFeedback && !otpFeedback.hasAttribute('hidden')) {
          otpFeedback.setAttribute('hidden', 'hidden');
        }
        var nextIdx = Math.min(start + digits.length, otpBoxes.length - 1);
        otpBoxes[nextIdx].focus();
        if (nextIdx === otpBoxes.length - 1 && digits.length === 6) {
          otpBoxes[nextIdx].select();
        }
      });
    });

    // Step 4 password listeners
    if (pwInput) pwInput.addEventListener('input', evaluatePasswordState);
    if (pwConfirmInput) pwConfirmInput.addEventListener('input', evaluatePasswordState);
    if (isEmailVerified) evaluatePasswordState();
  }

  // ---- Orders Page Tabs (Confirmed Orders vs Pending Payment) ---------
  var ordersTabsRoot = document.querySelector('[data-orders-tabs]');
  if (ordersTabsRoot) {
    var orderTabBtns = ordersTabsRoot.querySelectorAll('[data-orders-tab]');
    var orderPanels = ordersTabsRoot.querySelectorAll('[data-orders-panel]');

    function activateOrdersTab(tabKey, pushUrl) {
      var target = tabKey === 'pending' ? 'pending' : 'confirmed';
      orderTabBtns.forEach(function (btn) {
        var isSel = btn.getAttribute('data-orders-tab') === target;
        btn.classList.toggle('is-active', isSel);
        btn.setAttribute('aria-selected', isSel ? 'true' : 'false');
      });
      orderPanels.forEach(function (panel) {
        var isSel = panel.getAttribute('data-orders-panel') === target;
        if (isSel) panel.removeAttribute('hidden');
        else panel.setAttribute('hidden', '');
      });
      if (pushUrl && window.history && typeof window.history.replaceState === 'function') {
        try {
          var url = new URL(window.location.href);
          url.searchParams.set('tab', target);
          window.history.replaceState(null, '', url.pathname + url.search + url.hash);
        } catch (e) {}
      }
    }

    orderTabBtns.forEach(function (btn) {
      btn.addEventListener('click', function () {
        activateOrdersTab(btn.getAttribute('data-orders-tab'), true);
      });
    });

    ordersTabsRoot.querySelectorAll('[data-orders-switch]').forEach(function (btn) {
      btn.addEventListener('click', function () {
        activateOrdersTab(btn.getAttribute('data-orders-switch'), true);
      });
    });
  }

  // ---- Services Segmented Filter Bar ----------------------------------
  var serviceFilterBtns = document.querySelectorAll('[data-service-filter]');
  if (serviceFilterBtns.length > 0) {
    var vetSection = document.getElementById('veterinary');
    var groomSection = document.getElementById('grooming');
    serviceFilterBtns.forEach(function (btn) {
      btn.addEventListener('click', function () {
        var target = btn.getAttribute('data-service-filter');
        serviceFilterBtns.forEach(function (b) {
          b.classList.toggle('is-active', b === btn);
          b.setAttribute('aria-pressed', b === btn ? 'true' : 'false');
        });
        if (vetSection) {
          if (target === 'all' || target === 'veterinary') {
            animateStageIn(vetSection);
          } else {
            vetSection.setAttribute('hidden', 'hidden');
          }
        }
        if (groomSection) {
          if (target === 'all' || target === 'grooming') {
            animateStageIn(groomSection);
          } else {
            groomSection.setAttribute('hidden', 'hidden');
          }
        }
      });
    });
  }

  // ---- Customer Reviews Sticky Composer, Validation & Loading State ---
  var reviewWorkspace = document.querySelector('[data-reviews-workspace]');
  if (reviewWorkspace) {
    var reviewDock = reviewWorkspace.querySelector('[data-review-composer]');
    var reviewToggle = reviewWorkspace.querySelector('[data-review-composer-toggle]');
    var reviewForm = reviewWorkspace.querySelector('[data-review-form]');

    if (reviewDock && reviewToggle) {
      reviewToggle.addEventListener('click', function () {
        var expanded = reviewDock.classList.toggle('is-expanded');
        reviewToggle.setAttribute('aria-expanded', expanded ? 'true' : 'false');
        reviewToggle.textContent = expanded ? 'Minimize' : 'Expand';
      });
    }

    if (reviewForm) {
      var titleInput = reviewForm.querySelector('#review_title');
      var commentInput = reviewForm.querySelector('#comment');
      var charCounter = reviewForm.querySelector('[data-review-char-count]');
      var alertBox = reviewForm.querySelector('[data-review-form-alert]');
      var titleError = reviewForm.querySelector('[data-review-error="review_title"]');
      var commentError = reviewForm.querySelector('[data-review-error="comment"]');
      var reviewSubmitBtn = reviewForm.querySelector('[data-review-submit]');

      function syncReviewCharCount() {
        if (!commentInput || !charCounter) return;
        charCounter.textContent = (commentInput.value || '').length + ' / 1500';
      }

      function clearReviewError(errEl) {
        if (errEl) {
          errEl.textContent = '';
          errEl.setAttribute('hidden', 'hidden');
        }
      }

      if (titleInput) {
        titleInput.addEventListener('input', function () {
          clearReviewError(titleError);
          if (alertBox) alertBox.setAttribute('hidden', 'hidden');
        });
      }

      if (commentInput) {
        commentInput.addEventListener('input', function () {
          syncReviewCharCount();
          clearReviewError(commentError);
          if (alertBox) alertBox.setAttribute('hidden', 'hidden');
        });
        syncReviewCharCount();
      }

      reviewForm.addEventListener('submit', function (ev) {
        if (reviewForm._submitting) {
          ev.preventDefault();
          return;
        }

        var titleVal = (titleInput ? titleInput.value : '').trim();
        var commentVal = (commentInput ? commentInput.value : '').trim();
        var firstBad = null;

        clearReviewError(titleError);
        clearReviewError(commentError);
        if (alertBox) alertBox.setAttribute('hidden', 'hidden');

        if (titleVal === '' || titleVal.length > 150) {
          showErrorSmooth(titleError, 'Enter a short headline for your review (max 150 characters).');
          firstBad = firstBad || titleInput;
        }
        if (commentVal.length < 5 || commentVal.length > 1500) {
          showErrorSmooth(commentError, 'Share a few words about your experience (5 to 1500 characters).');
          firstBad = firstBad || commentInput;
        }

        if (firstBad) {
          ev.preventDefault();
          if (reviewDock && !reviewDock.classList.contains('is-expanded')) {
            reviewDock.classList.add('is-expanded');
            if (reviewToggle) {
              reviewToggle.setAttribute('aria-expanded', 'true');
              reviewToggle.textContent = 'Minimize';
            }
          }
          if (alertBox) {
            showErrorSmooth(alertBox, 'Please fix the highlighted review fields before submitting.');
          }
          firstBad.focus();
          return;
        }

        reviewForm._submitting = true;
        if (reviewSubmitBtn) {
          reviewSubmitBtn.disabled = true;
          reviewSubmitBtn.textContent = 'Submitting review...';
        }
      });
    }
  }

  // ---- Homepage Business Unit Image Fallback ------------------------
  document.querySelectorAll('[data-fallback-img]').forEach(function (img) {
    function revealFallback() {
      var media = img.closest('[data-unit-media]');
      if (!media) return;
      media.classList.add('is-image-error');
      img.hidden = true;
      var fallback = media.querySelector('.home-unit-fallback');
      if (fallback) {
        fallback.hidden = false;
      }
    }

    img.addEventListener('error', revealFallback);
    if (img.complete && img.naturalWidth === 0) {
      revealFallback();
    }
  });

  // ---- Live Grooming Appointment Selection Summary --------------------
  var apptForm = document.querySelector('[data-appointment-form]');
  if (apptForm) {
    var summaryText = apptForm.querySelector('[data-appointment-summary]');
    var checkboxes = apptForm.querySelectorAll('input[type="checkbox"][data-price]');
    var updateApptSummary = function () {
      if (!summaryText) return;
      var petsSelected = {};
      var count = 0;
      var total = 0;
      var mins = 0;
      checkboxes.forEach(function (cb) {
        if (cb.checked) {
          count += 1;
          total += parseFloat(cb.getAttribute('data-price') || '0');
          mins += parseInt(cb.getAttribute('data-mins') || '0', 10);
          var petId = cb.getAttribute('data-pet-id');
          if (petId) petsSelected[petId] = true;
        }
      });
      var petCount = Object.keys(petsSelected).length;
      var nextMsg = count === 0
        ? 'Select at least one service for your pet(s) below.'
        : count + ' service' + (count === 1 ? '' : 's') + ' selected across ' + petCount + ' pet' + (petCount === 1 ? '' : 's') + ' · Est. ' + mins + ' mins · ₱' + total.toFixed(2);
      animateTextSwap(summaryText, nextMsg);
    };
    checkboxes.forEach(function (cb) {
      cb.addEventListener('change', updateApptSummary);
    });
    updateApptSummary();
  }

  // ---- Pet Photo Live Preview (Create / Edit Pet) ---------------------
  var petForm = document.querySelector('[data-pet-form]');
  if (petForm) {
    var petPhotoInput = petForm.querySelector('[data-pet-photo-input]');
    var petPhotoPreview = petForm.querySelector('[data-pet-photo-preview]');
    var petPhotoImg = petForm.querySelector('[data-pet-photo-img]');
    var petPhotoPlaceholder = petForm.querySelector('[data-pet-photo-placeholder]');
    var petPhotoRemove = petForm.querySelector('[data-pet-photo-remove]');
    var initialPetPhotoSrc = petPhotoImg ? (petPhotoImg.getAttribute('src') || '') : '';
    var activeObjectUrl = null;

    function showPetPreviewSrc(src) {
      if (!petPhotoImg || !petPhotoPlaceholder || !petPhotoPreview) return;
      if (src) {
        petPhotoImg.src = src;
        petPhotoImg.removeAttribute('hidden');
        petPhotoPlaceholder.setAttribute('hidden', '');
        petPhotoPreview.classList.add('has-image');
      } else {
        petPhotoImg.removeAttribute('src');
        petPhotoImg.setAttribute('hidden', '');
        petPhotoPlaceholder.removeAttribute('hidden');
        petPhotoPreview.classList.remove('has-image');
      }
    }

    if (petPhotoInput) {
      petPhotoInput.addEventListener('change', function () {
        if (activeObjectUrl) {
          URL.revokeObjectURL(activeObjectUrl);
          activeObjectUrl = null;
        }
        var file = petPhotoInput.files && petPhotoInput.files[0];
        if (file) {
          if (petPhotoRemove) petPhotoRemove.checked = false;
          activeObjectUrl = URL.createObjectURL(file);
          showPetPreviewSrc(activeObjectUrl);
        } else {
          showPetPreviewSrc(petPhotoRemove && petPhotoRemove.checked ? '' : initialPetPhotoSrc);
        }
      });
    }

    if (petPhotoRemove) {
      petPhotoRemove.addEventListener('change', function () {
        if (petPhotoRemove.checked) {
          if (petPhotoInput) petPhotoInput.value = '';
          if (activeObjectUrl) {
            URL.revokeObjectURL(activeObjectUrl);
            activeObjectUrl = null;
          }
          showPetPreviewSrc('');
        } else {
          showPetPreviewSrc(initialPetPhotoSrc);
        }
      });
    }
  }

  // ---- Reusable Animated Searchable Barangay Combobox -----------------
  var initBarangayCombobox = function (wrap) {
    if (!wrap || wrap._brgyInit) return;
    wrap._brgyInit = true;
    var hiddenEl = wrap.querySelector('[data-brgy-hidden]');
    var inputEl = wrap.querySelector('[data-brgy-input]');
    var dropdownEl = wrap.querySelector('[data-brgy-dropdown]');
    var emptyEl = wrap.querySelector('[data-brgy-empty]');
    if (!hiddenEl || !inputEl || !dropdownEl) return;

    var opts = Array.prototype.slice.call(dropdownEl.querySelectorAll('[data-brgy-option]'));
    var groupLabels = Array.prototype.slice.call(dropdownEl.querySelectorAll('[data-brgy-group]'));
    var activeIdx = -1;

    var getVisibleOpts = function () {
      return opts.filter(function (o) { return !o.hasAttribute('hidden'); });
    };

    var syncActive = function () {
      var vis = getVisibleOpts();
      opts.forEach(function (o) { o.classList.remove('is-active'); });
      if (activeIdx >= 0 && activeIdx < vis.length) {
        vis[activeIdx].classList.add('is-active');
        if (typeof vis[activeIdx].scrollIntoView === 'function') {
          vis[activeIdx].scrollIntoView({ block: 'nearest' });
        }
      }
    };

    var openList = function () {
      if (inputEl.disabled) return;
      wrap.classList.add('is-open');
      inputEl.setAttribute('aria-expanded', 'true');
    };

    var closeList = function () {
      wrap.classList.remove('is-open');
      inputEl.setAttribute('aria-expanded', 'false');
      activeIdx = -1;
      opts.forEach(function (o) { o.classList.remove('is-active'); });
    };

    wrap._closeList = closeList;

    var filterList = function (shouldOpen) {
      if (inputEl.disabled) return;
      var q = (inputEl.value || '').trim().toLowerCase().replace(/^brgy\.?\s+|^barangay\s+/i, '');
      var qAlt = q.replace(/\bsta\.?\b/g, 'santa');
      var groupHasMatch = {};
      var shownCount = 0;

      opts.forEach(function (opt) {
        var name = (opt.getAttribute('data-brgy-name') || opt.textContent || '').toLowerCase();
        var dist = (opt.getAttribute('data-brgy-district') || '').toLowerCase();
        var isOutside = opt.getAttribute('data-outside') === '1';
        var match = q === '' || name.indexOf(q) !== -1 || name.indexOf(qAlt) !== -1 || dist.indexOf(q) !== -1 || (isOutside && 'outside'.indexOf(q) !== -1);
        if (match) {
          opt.removeAttribute('hidden');
          shownCount++;
          var grp = opt.getAttribute('data-brgy-district');
          if (grp) groupHasMatch[grp] = true;
        } else {
          opt.setAttribute('hidden', '');
        }
      });

      groupLabels.forEach(function (lbl) {
        var grp = lbl.getAttribute('data-brgy-group') || '';
        if (groupHasMatch[grp]) lbl.removeAttribute('hidden');
        else lbl.setAttribute('hidden', '');
      });

      if (emptyEl) {
        if (shownCount === 0) emptyEl.removeAttribute('hidden');
        else emptyEl.setAttribute('hidden', '');
      }

      activeIdx = -1;
      if (shouldOpen) openList();
    };

    var selectOption = function (opt) {
      if (!opt) return;
      var val = opt.getAttribute('data-brgy-value') || '';
      var name = opt.getAttribute('data-brgy-name') || opt.textContent || '';
      hiddenEl.value = val;
      inputEl.value = name;
      opts.forEach(function (o) {
        o.classList.toggle('is-selected', o === opt);
      });
      closeList();
      hiddenEl.dispatchEvent(new Event('change', { bubbles: true }));
    };

    wrap._getSelectedOption = function () {
      var cur = (hiddenEl.value || '').trim();
      if (!cur) return null;
      for (var i = 0; i < opts.length; i++) {
        if ((opts[i].getAttribute('data-brgy-value') || '') === cur) {
          return opts[i];
        }
      }
      return null;
    };

    inputEl.addEventListener('focus', function () {
      if (inputEl.disabled) return;
      filterList(true);
    });
    inputEl.addEventListener('click', function () {
      if (inputEl.disabled) return;
      filterList(true);
    });
    inputEl.addEventListener('input', function () {
      if (inputEl.disabled) return;
      var sel = wrap._getSelectedOption();
      var typed = (inputEl.value || '').trim().toLowerCase();
      if (!sel || (sel.getAttribute('data-brgy-name') || '').trim().toLowerCase() !== typed) {
        if (hiddenEl.value !== '') {
          hiddenEl.value = '';
          opts.forEach(function (o) { o.classList.remove('is-selected'); });
          hiddenEl.dispatchEvent(new Event('change', { bubbles: true }));
        }
      }
      filterList(true);
    });
    inputEl.addEventListener('keydown', function (ev) {
      if (inputEl.disabled) return;
      var isOpen = wrap.classList.contains('is-open');
      var vis = getVisibleOpts();
      if (ev.key === 'ArrowDown') {
        ev.preventDefault();
        if (!isOpen) {
          filterList(true);
          vis = getVisibleOpts();
        }
        if (vis.length > 0) {
          activeIdx = (activeIdx + 1) % vis.length;
          syncActive();
        }
      } else if (ev.key === 'ArrowUp' && isOpen && vis.length > 0) {
        ev.preventDefault();
        activeIdx = (activeIdx <= 0 ? vis.length : activeIdx) - 1;
        syncActive();
      } else if (ev.key === 'Enter' && isOpen) {
        if (activeIdx >= 0 && activeIdx < vis.length) {
          ev.preventDefault();
          selectOption(vis[activeIdx]);
        } else if (vis.length === 1) {
          ev.preventDefault();
          selectOption(vis[0]);
        }
      } else if (ev.key === 'Escape' && isOpen) {
        ev.preventDefault();
        ev.stopPropagation();
        closeList();
      }
    });
    opts.forEach(function (opt) {
      opt.addEventListener('mousedown', function (ev) {
        ev.preventDefault();
        selectOption(opt);
      });
    });
    document.addEventListener('mousedown', function (ev) {
      if (!wrap.contains(ev.target)) {
        closeList();
      }
    });
  };

  document.querySelectorAll('[data-brgy-combo]').forEach(initBarangayCombobox);

  // ---- Checkout Fulfillment Progressive Feedback ----------------------
  var checkoutForm = document.querySelector('[data-checkout-form]');
  if (checkoutForm) {
    var deliveryWrap = checkoutForm.querySelector('[data-delivery-fields]');
    var deliveryHint = checkoutForm.querySelector('[data-delivery-hint]');
    var submitBtn = checkoutForm.querySelector('[data-checkout-submit]');
    var summaryBox = document.querySelector('[data-checkout-summary]');
    var subtotalEl = summaryBox ? summaryBox.querySelector('[data-checkout-subtotal]') : null;
    var feeEl = summaryBox ? summaryBox.querySelector('[data-checkout-delivery-fee]') : null;
    var feeNoteEl = summaryBox ? summaryBox.querySelector('[data-checkout-delivery-note]') : null;
    var totalEl = summaryBox ? summaryBox.querySelector('[data-checkout-total]') : null;
    var radios = checkoutForm.querySelectorAll('input[name="fulfillment_method"]');
    var paymentRadios = checkoutForm.querySelectorAll('input[name="payment_method"]');
    var barangayCombo = checkoutForm.querySelector('[data-checkout-barangay-combo]');
    var barangayHidden = checkoutForm.querySelector('[data-barangay-select]');
    var streetInput = checkoutForm.querySelector('#address_line1');
    var pickupRadio = checkoutForm.querySelector('#fulfillment-pickup-radio');
    var deliveryRadio = checkoutForm.querySelector('#fulfillment-delivery-radio');
    var deliveryLabel = checkoutForm.querySelector('#fulfillment-delivery-label');
    var deliveryUnavailablePill = checkoutForm.querySelector('#delivery-unavailable-pill');
    var deliveryRadioCaption = checkoutForm.querySelector('#delivery-radio-caption');
    var outsideNotice = checkoutForm.querySelector('#outside-barangay-notice');
    var quoteBanner = checkoutForm.querySelector('#barangay-quote-banner');
    var quoteBrgyEl = quoteBanner ? quoteBanner.querySelector('[data-quote-brgy]') : null;
    var quoteKmEl = quoteBanner ? quoteBanner.querySelector('[data-quote-km]') : null;
    var quoteFeeEl = quoteBanner ? quoteBanner.querySelector('[data-quote-fee]') : null;

    var formatPhpMoney = function (num) {
      var val = Number(num || 0);
      return '₱' + val.toLocaleString('en-PH', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
    };

    var updatePaymentButtonLabel = function () {
      if (!submitBtn) return;
      var selPay = checkoutForm.querySelector('input[name="payment_method"]:checked');
      var val = selPay ? selPay.value : '';
      if (val === 'gcash') {
        submitBtn.textContent = 'Pay with GCash';
      } else if (val === 'maya') {
        submitBtn.textContent = 'Pay with Maya';
      } else {
        submitBtn.textContent = 'Place order';
      }
    };

    var updateFulfillment = function () {
      var unitDeliveryEnabled = checkoutForm.getAttribute('data-delivery-unit-enabled') === '1';
      var subtotalRaw = parseFloat(checkoutForm.getAttribute('data-subtotal-raw') || '0') || 0;
      var subtotalFmt = checkoutForm.getAttribute('data-subtotal-formatted') || formatPhpMoney(subtotalRaw);
      var pickupFeeFmt = checkoutForm.getAttribute('data-pickup-fee-formatted') || formatPhpMoney(0);
      var pickupTotalFmt = checkoutForm.getAttribute('data-pickup-total-formatted') || subtotalFmt;
      var originName = checkoutForm.getAttribute('data-origin-barangay') || 'Tetuan';
      var noPayment = checkoutForm.getAttribute('data-no-payment-available') === '1';

      var selOpt = (barangayCombo && typeof barangayCombo._getSelectedOption === 'function')
        ? barangayCombo._getSelectedOption()
        : null;
      var rawVal = barangayHidden ? (barangayHidden.value || '').trim() : '';
      var isOutside = Boolean((selOpt && selOpt.getAttribute('data-outside') === '1') || rawVal === 'OUTSIDE');
      var hasSupportedBarangay = Boolean(selOpt && rawVal !== '' && !isOutside && selOpt.getAttribute('data-brgy-fee') !== null);
      var hasStreet = Boolean(streetInput && streetInput.value.trim() !== '');

      if (deliveryRadio) {
        var disableDelivery = !unitDeliveryEnabled || isOutside;
        deliveryRadio.disabled = disableDelivery;
        if (deliveryLabel) {
          deliveryLabel.style.opacity = disableDelivery ? '0.6' : '';
          deliveryLabel.style.cursor = disableDelivery ? 'not-allowed' : '';
        }
        if (deliveryUnavailablePill) {
          deliveryUnavailablePill.hidden = !disableDelivery;
        }
        if (disableDelivery && deliveryRadio.checked && pickupRadio) {
          pickupRadio.checked = true;
        }
      }
      if (outsideNotice) {
        outsideNotice.hidden = !isOutside;
      }

      var selected = checkoutForm.querySelector('input[name="fulfillment_method"]:checked');
      var isDelivery = Boolean(selected && selected.value === 'delivery');

      if (quoteBanner) {
        if (hasSupportedBarangay) {
          var bName = selOpt.getAttribute('data-brgy-name') || '';
          var bKm = parseFloat(selOpt.getAttribute('data-brgy-km') || '0') || 0;
          var bFee = parseFloat(selOpt.getAttribute('data-brgy-fee') || '0') || 0;
          var isSame = selOpt.getAttribute('data-brgy-same') === '1';
          if (quoteBrgyEl) quoteBrgyEl.textContent = bName;
          if (quoteKmEl) quoteKmEl.textContent = isSame ? 'Same Barangay · ~0.00 km' : ('~' + bKm.toFixed(2) + ' km');
          if (quoteFeeEl) quoteFeeEl.textContent = formatPhpMoney(bFee);
          quoteBanner.hidden = false;
          if (deliveryRadioCaption) {
            deliveryRadioCaption.textContent = bName + ' (' + (isSame ? 'Same Barangay' : '~' + bKm.toFixed(2) + ' km') + ') · ' + formatPhpMoney(bFee) + ' fee';
          }
        } else {
          quoteBanner.hidden = true;
          if (deliveryRadioCaption && isOutside) {
            deliveryRadioCaption.textContent = 'Unavailable outside our 35 supported Zamboanga City barangays (Store Pickup only)';
          }
        }
      }

      if (deliveryWrap) {
        deliveryWrap.classList.toggle('is-dimmed', !isDelivery && !isOutside);
      }
      if (deliveryHint) {
        animateTextSwap(
          deliveryHint,
          isDelivery
            ? 'Required for delivery: choose a supported Zamboanga City barangay and enter your Drive / Street.'
            : 'Store Pickup selected (no delivery fee). Choose a supported barangay if you prefer delivery.'
        );
      }
      if (subtotalEl && subtotalFmt !== '') {
        subtotalEl.textContent = subtotalFmt;
      }
      if (feeEl && totalEl) {
        if (!isDelivery) {
          feeEl.textContent = pickupFeeFmt;
          totalEl.textContent = pickupTotalFmt;
          if (feeNoteEl) feeNoteEl.textContent = '(Pickup — no delivery fee)';
        } else if (hasSupportedBarangay) {
          var feeVal = parseFloat(selOpt.getAttribute('data-brgy-fee') || '0') || 0;
          var kmVal = parseFloat(selOpt.getAttribute('data-brgy-km') || '0') || 0;
          var brgyLabel = selOpt.getAttribute('data-brgy-name') || '';
          feeEl.textContent = formatPhpMoney(feeVal);
          totalEl.textContent = formatPhpMoney(subtotalRaw + feeVal);
          if (feeNoteEl) {
            feeNoteEl.textContent = '(' + brgyLabel + ' · ~' + kmVal.toFixed(2) + ' km from ' + originName + ')';
          }
        } else {
          feeEl.textContent = 'Select barangay';
          totalEl.textContent = subtotalFmt;
          if (feeNoteEl) feeNoteEl.textContent = '(Select a supported Zamboanga City barangay)';
        }
      }
      if (submitBtn) {
        submitBtn.disabled = noPayment || (isDelivery && (!unitDeliveryEnabled || !hasSupportedBarangay || !hasStreet));
      }
    };
    radios.forEach(function (r) {
      r.addEventListener('change', updateFulfillment);
    });
    if (barangayHidden) {
      barangayHidden.addEventListener('change', updateFulfillment);
    }
    if (streetInput) {
      streetInput.addEventListener('input', updateFulfillment);
    }
    paymentRadios.forEach(function (r) {
      r.addEventListener('change', updatePaymentButtonLabel);
    });
    updateFulfillment();
    updatePaymentButtonLabel();

    // Open temporary GCash / Maya payment gateway link in a new tab synchronously on submit
    checkoutForm.addEventListener('submit', function (ev) {
      var selPay = checkoutForm.querySelector('input[name="payment_method"]:checked');
      var payVal = selPay ? selPay.value : '';
      if (payVal !== 'gcash' && payVal !== 'maya') {
        return;
      }
      ev.preventDefault();
      if (checkoutForm._submitting) {
        return;
      }
      checkoutForm._submitting = true;
      if (submitBtn) {
        submitBtn.disabled = true;
        submitBtn.textContent = payVal === 'maya' ? 'Opening Maya…' : 'Opening GCash…';
      }

      var existingErrBox = checkoutForm.parentNode
        ? checkoutForm.parentNode.querySelector('[data-checkout-ajax-errors]')
        : null;
      if (existingErrBox) {
        existingErrBox.remove();
      }

      // Open the new window synchronously during the user's click/submit gesture so popup blockers allow it
      var gwWin = null;
      try {
        gwWin = window.open('about:blank', '_blank');
        if (gwWin && gwWin.document) {
          var bg = payVal === 'maya' ? '#091b18' : '#0057e7';
          var brand = payVal === 'maya' ? 'Maya' : 'GCash';
          gwWin.document.open();
          gwWin.document.write(
            '<!DOCTYPE html><html lang="en"><head><meta charset="UTF-8"><title>Connecting to ' + brand + '…</title>' +
            '<style>body{margin:0;min-height:100vh;display:flex;flex-direction:column;font-family:system-ui,sans-serif;background:#eceff4;color:#1b2a4a}' +
            '.h{height:96px;background:' + bg + ';display:flex;align-items:center;justify-content:center;color:#fff;font-size:1.4rem;font-weight:700}' +
            '.b{margin:48px auto;background:#fff;padding:28px 36px;border-radius:10px;box-shadow:0 8px 24px rgba(15,23,42,.08);text-align:center;font-weight:600}</style>' +
            '</head><body><div class="h">' + brand + '</div><div class="b">Preparing your secure ' + brand + ' payment link…</div></body></html>'
          );
          gwWin.document.close();
        }
      } catch (e) {
        gwWin = null;
      }

      var showCheckoutErrors = function (errs) {
        var list = Array.isArray(errs) && errs.length ? errs : ['Could not start online checkout. Please try again.'];
        var wrap = document.createElement('div');
        wrap.setAttribute('data-checkout-ajax-errors', '1');
        list.forEach(function (msg) {
          var el = document.createElement('div');
          el.className = 'flash flash-error';
          el.setAttribute('role', 'alert');
          el.textContent = String(msg);
          wrap.appendChild(el);
        });
        if (checkoutForm.parentNode) {
          checkoutForm.parentNode.insertBefore(wrap, checkoutForm);
        }
        wrap.scrollIntoView({ behavior: reducedMotion ? 'auto' : 'smooth', block: 'nearest' });
      };

      var body = new URLSearchParams(new FormData(checkoutForm));
      fetch(checkoutForm.getAttribute('action'), {
        method: 'POST',
        headers: {
          'Content-Type': 'application/x-www-form-urlencoded',
          'Accept': 'application/json',
          'X-Requested-With': 'XMLHttpRequest'
        },
        body: body.toString()
      })
        .then(function (resp) {
          return resp.json().catch(function () {
            return { ok: false, errors: ['Unexpected response from server. Please try again.'] };
          });
        })
        .then(function (data) {
          if (data && typeof data.csrf_token === 'string' && data.csrf_token !== '') {
            var csrfInp = checkoutForm.querySelector('input[name="csrf_token"]');
            if (csrfInp) csrfInp.value = data.csrf_token;
          }

          if (data && data.ok && data.redirect_url) {
            if (gwWin && !gwWin.closed) {
              gwWin.location.href = data.redirect_url;
              if (data.attempt_url) {
                window.location.href = data.attempt_url;
                return;
              }
            }
            window.location.href = data.redirect_url;
            return;
          }

          if (gwWin && !gwWin.closed) {
            try { gwWin.close(); } catch (e) {}
          }
          checkoutForm._submitting = false;
          updateFulfillment();
          updatePaymentButtonLabel();
          showCheckoutErrors(data ? data.errors : null);
        })
        .catch(function () {
          if (gwWin && !gwWin.closed) {
            try { gwWin.close(); } catch (e) {}
          }
          checkoutForm._submitting = false;
          updateFulfillment();
          updatePaymentButtonLabel();
          showCheckoutErrors(['Network error while connecting to checkout. Please try again.']);
        });
    });
  }

  // ---- Dynamic Business-Unit Position & Role Filtering (Super Admin) ---
  document.querySelectorAll('[data-unit-position-form]').forEach(function (form) {
    var unitSelect = form.querySelector('[data-unit-select]');
    var posSelect = form.querySelector('[data-position-select]');
    var roleCheckboxes = form.querySelectorAll('input[type="checkbox"][name="roles[]"]');
    if (!unitSelect || !posSelect) return;

    var positionCatalog = [];
    Array.prototype.forEach.call(posSelect.querySelectorAll('option[data-unit-id]'), function (opt) {
      positionCatalog.push({
        value: opt.value,
        text: (opt.textContent || '').trim(),
        unitId: (opt.getAttribute('data-unit-id') || '').trim(),
        defaultRoles: (opt.getAttribute('data-default-roles') || '').trim()
      });
    });
    var initialPosValue = posSelect.value || '';
    var autoCheckedByPosition = {};

    roleCheckboxes.forEach(function (cb) {
      cb.addEventListener('change', function () {
        delete autoCheckedByPosition[cb.value];
      });
    });

    function syncPositionRoles() {
      roleCheckboxes.forEach(function (cb) {
        if (autoCheckedByPosition[cb.value]) {
          cb.checked = false;
          delete autoCheckedByPosition[cb.value];
        }
      });

      var selectedPosOpt = posSelect.options[posSelect.selectedIndex];
      var rawRoles = selectedPosOpt ? (selectedPosOpt.getAttribute('data-default-roles') || '').trim() : '';
      if (!rawRoles) return;

      var targetRoles = rawRoles.split(',').map(function (r) { return r.trim(); }).filter(Boolean);
      roleCheckboxes.forEach(function (cb) {
        if (!cb.disabled && targetRoles.indexOf(cb.value) !== -1) {
          if (!cb.checked) {
            cb.checked = true;
            autoCheckedByPosition[cb.value] = true;
          }
        }
      });
    }

    function syncUnitOptions() {
      var selectedUnit = (unitSelect.value || '').trim();
      var hasUnit = selectedUnit !== '';

      if (positionCatalog.length > 0) {
        var prevValue = posSelect.value || initialPosValue;
        initialPosValue = '';
        posSelect.innerHTML = '';

        var placeholderOpt = document.createElement('option');
        placeholderOpt.value = '';
        placeholderOpt.textContent = hasUnit ? 'Select default position...' : 'Select business unit first...';
        posSelect.appendChild(placeholderOpt);

        if (!hasUnit) {
          posSelect.disabled = true;
          posSelect.value = '';
        } else {
          posSelect.disabled = false;
          var matchedPrev = false;
          positionCatalog.forEach(function (item) {
            if (item.unitId !== selectedUnit) return;
            var opt = document.createElement('option');
            opt.value = item.value;
            opt.textContent = item.text;
            opt.setAttribute('data-unit-id', item.unitId);
            if (item.defaultRoles !== '') {
              opt.setAttribute('data-default-roles', item.defaultRoles);
            }
            if (prevValue !== '' && item.value === prevValue) {
              opt.selected = true;
              matchedPrev = true;
            }
            posSelect.appendChild(opt);
          });
          if (!matchedPrev) {
            posSelect.value = '';
          }
        }
      } else {
        var optgroups = posSelect.querySelectorAll('optgroup[data-unit-group]');
        optgroups.forEach(function (og) {
          var groupUnit = og.getAttribute('data-unit-group');
          var match = !hasUnit || groupUnit === selectedUnit;
          og.disabled = !match;
          og.hidden = !match;
        });
        var currentOpt = posSelect.options[posSelect.selectedIndex];
        if (currentOpt && currentOpt.parentElement && currentOpt.parentElement.tagName === 'OPTGROUP') {
          if (currentOpt.parentElement.disabled) {
            posSelect.value = '';
          }
        }
      }

      var selectedUnitOpt = unitSelect.options[unitSelect.selectedIndex];
      var selectedUnitName = selectedUnitOpt ? (selectedUnitOpt.getAttribute('data-unit-name') || '').trim() : '';
      var isVet = selectedUnitName === 'Veterinary Clinic' || (selectedUnitName === '' && selectedUnit === '2');

      roleCheckboxes.forEach(function (cb) {
        var label = cb.closest('label.check');
        var requiredUnit = label ? (label.getAttribute('data-role-unit') || '').trim() : '';
        var isClinical = label && label.getAttribute('data-clinical-role') === '1';
        var unitAllowed = true;
        if (requiredUnit !== '') {
          unitAllowed = selectedUnitName !== '' && selectedUnitName === requiredUnit;
        } else if (isClinical) {
          unitAllowed = isVet;
        }
        var shouldDisable = !hasUnit || !unitAllowed;
        cb.disabled = shouldDisable;
        if (shouldDisable) {
          cb.checked = false;
          delete autoCheckedByPosition[cb.value];
        }
        if (label) {
          label.classList.toggle('is-disabled', shouldDisable);
          if (shouldDisable) {
            label.setAttribute('aria-disabled', 'true');
          } else {
            label.removeAttribute('aria-disabled');
          }
          label.style.opacity = '';
        }
      });

      syncPositionRoles();
    }

    unitSelect.addEventListener('change', syncUnitOptions);
    posSelect.addEventListener('change', syncPositionRoles);
    window.addEventListener('pageshow', syncUnitOptions);
    syncUnitOptions();
  });

  // ---- System Administrator Provisioning Form: Auto-Derived Position & Email Validation ---
  document.querySelectorAll('[data-sysadmin-provision-form]').forEach(function (form) {
    var unitSelect = form.querySelector('[data-sysadmin-unit-select]');
    var posDisplay = form.querySelector('[data-sysadmin-position-display]');
    var emailInput = form.querySelector('#sa_email');
    var emailError = form.querySelector('[data-sa-email-error]');
    var strictEmailPattern = /^[^\s@]+@[^\s@]+\.[a-zA-Z]{2,}$/;

    function syncDerivedPosition() {
      if (!unitSelect || !posDisplay) return;
      var selectedOpt = unitSelect.options[unitSelect.selectedIndex];
      var posText = selectedOpt ? (selectedOpt.getAttribute('data-sysadmin-position') || '').trim() : '';
      var placeholder = posDisplay.getAttribute('data-placeholder') || 'Select a business unit to assign position';
      if (posText !== '') {
        posDisplay.textContent = posText;
        posDisplay.classList.remove('is-placeholder');
      } else {
        posDisplay.textContent = placeholder;
        posDisplay.classList.add('is-placeholder');
      }
    }

    function validateSysAdminEmail(showEmptyError) {
      if (!emailInput || !emailError) return true;
      var val = (emailInput.value || '').trim();
      if (val === '') {
        if (!showEmptyError) {
          emailError.setAttribute('hidden', 'hidden');
          emailError.textContent = '';
          emailInput.setAttribute('aria-invalid', 'false');
          return true;
        }
        emailInput.setAttribute('aria-invalid', 'true');
        showErrorSmooth(emailError, 'Enter a valid email address (for example, name@vetgrpet.local).');
        return false;
      }
      if (val.length > 255 || !strictEmailPattern.test(val)) {
        emailInput.setAttribute('aria-invalid', 'true');
        showErrorSmooth(emailError, 'Enter a valid email address (for example, name@vetgrpet.local).');
        return false;
      }
      emailError.setAttribute('hidden', 'hidden');
      emailError.textContent = '';
      emailInput.setAttribute('aria-invalid', 'false');
      return true;
    }

    if (unitSelect && posDisplay) {
      unitSelect.addEventListener('change', syncDerivedPosition);
      window.addEventListener('pageshow', syncDerivedPosition);
      syncDerivedPosition();
    }

    if (emailInput && emailError) {
      var emailTouched = !emailError.hasAttribute('hidden') && (emailError.textContent || '').trim() !== '';
      emailInput.addEventListener('blur', function () {
        emailTouched = true;
        validateSysAdminEmail(false);
      });
      emailInput.addEventListener('input', function () {
        if (emailTouched || emailInput.getAttribute('aria-invalid') === 'true') {
          validateSysAdminEmail(false);
        }
      });
      form.addEventListener('submit', function (ev) {
        emailTouched = true;
        if (!validateSysAdminEmail(true)) {
          ev.preventDefault();
          emailInput.focus();
        }
      });
    }
  });

  // ---- Confirmation Guard & Double-Submit Guard (Idempotent for Dynamic Regions) ----
  function bindConfirmAndDoubleSubmitIn(root) {
    if (!root || typeof root.querySelectorAll !== 'function') return;

    root.querySelectorAll('[data-confirm-action]').forEach(function (el) {
      if (el._pawConfirmBound) return;
      el._pawConfirmBound = true;
      var msg = el.getAttribute('data-confirm-action');
      if (el.tagName === 'FORM') {
        el.addEventListener('submit', function (ev) {
          if (el._submitting) {
            ev.preventDefault();
            return;
          }
          if (msg && !window.confirm(msg)) ev.preventDefault();
        });
        return;
      }
      el.addEventListener('click', function (ev) {
        if (msg && !window.confirm(msg)) ev.preventDefault();
      });
    });

    root.querySelectorAll('form[data-prevent-double-submit]').forEach(function (form) {
      if (form._pawDoubleSubmitBound) return;
      form._pawDoubleSubmitBound = true;
      form.addEventListener('submit', function (ev) {
        if (ev.defaultPrevented) return;
        if (form.hasAttribute('data-async-mutate')) return;
        if (form._submitting) {
          ev.preventDefault();
          return;
        }
        form._submitting = true;
        var pendingLabel = (form.getAttribute('data-prevent-double-submit') || '').trim();
        var buttons = form.querySelectorAll('button[type="submit"], button:not([type]), input[type="submit"]');
        buttons.forEach(function (btn) {
          btn.disabled = true;
          btn.classList.add('is-loading');
          btn.setAttribute('aria-busy', 'true');
          if (pendingLabel) {
            if (btn.tagName === 'INPUT') {
              btn.setAttribute('data-original-text', btn.value);
              btn.value = pendingLabel;
            } else {
              btn.setAttribute('data-original-text', btn.textContent);
              btn.textContent = pendingLabel;
            }
          }
        });
      });
    });
  }

  bindConfirmAndDoubleSubmitIn(document);

  window.addEventListener('pageshow', function (ev) {
    if (!ev.persisted) return;
    document.querySelectorAll('form[data-prevent-double-submit]').forEach(function (form) {
      form._submitting = false;
      form.querySelectorAll('button[type="submit"], button:not([type]), input[type="submit"]').forEach(function (btn) {
        btn.disabled = false;
        btn.classList.remove('is-loading');
        btn.removeAttribute('aria-busy');
        var orig = btn.getAttribute('data-original-text');
        if (orig !== null) {
          if (btn.tagName === 'INPUT') {
            btn.value = orig;
          } else {
            btn.textContent = orig;
          }
        }
      });
    });
  });

  // ---- Native <dialog> modals (delegated open + idempotent lifecycle binding) ---
  function syncBodyModalLock() {
    var hasOpenOverlay = !!document.querySelector('dialog.modal[open], .ui-drawer:not([hidden])');
    document.body.classList.toggle('has-modal-open', hasOpenOverlay);
  }

  function bindDialogModalsIn(root) {
    if (!root || typeof root.querySelectorAll !== 'function') return;
    root.querySelectorAll('dialog.modal').forEach(function (dlg) {
      if (dlg._pawDialogBound) return;
      dlg._pawDialogBound = true;

      dlg.querySelectorAll('[data-modal-close]').forEach(function (b) {
        b.addEventListener('click', function () {
          if (typeof dlg._beforeClose === 'function' && dlg._beforeClose() === false) {
            return;
          }
          dlg.close();
        });
      });

      var mouseDownOnBackdrop = false;
      dlg.addEventListener('mousedown', function (ev) {
        mouseDownOnBackdrop = (ev.target === dlg);
      });
      dlg.addEventListener('click', function (ev) {
        if (ev.target === dlg && mouseDownOnBackdrop) {
          if (typeof dlg._beforeClose === 'function' && dlg._beforeClose() === false) {
            mouseDownOnBackdrop = false;
            return;
          }
          dlg.close();
        }
        mouseDownOnBackdrop = false;
      });

      dlg.addEventListener('cancel', function (ev) {
        if (typeof dlg._beforeClose === 'function' && dlg._beforeClose() === false) {
          ev.preventDefault();
        }
      });

      dlg.addEventListener('close', function () {
        syncBodyModalLock();
        if (dlg._triggerBtn && dlg._triggerBtn.isConnected && typeof dlg._triggerBtn.focus === 'function') {
          dlg._triggerBtn.focus();
        }
        dlg._triggerBtn = null;
      });
    });
  }

  document.addEventListener('click', function (ev) {
    var btn = ev.target && ev.target.closest ? ev.target.closest('[data-modal-open]') : null;
    if (!btn) return;
    if (btn.tagName === 'TR' && ev.target.closest && ev.target.closest('a, button, input, select, form')) return;
    var dlgId = btn.getAttribute('data-modal-open');
    var dlg = dlgId ? document.getElementById(dlgId) : null;
    if (dlg && typeof dlg.showModal === 'function') {
      bindDialogModalsIn(dlg.parentElement || document);
      dlg._triggerBtn = btn;
      document.body.classList.add('has-modal-open');
      if (!dlg.open) {
        dlg.showModal();
      }
      validateEmployeeModal();
      validateAssignExistingModal();
      var closeBtn = dlg.querySelector('[data-modal-close]');
      if (closeBtn && typeof closeBtn.focus === 'function') {
        setTimeout(function () { closeBtn.focus(); }, 40);
      }
    }
  });

  document.addEventListener('keydown', function (ev) {
    if (ev.key !== 'Enter' && ev.key !== ' ') return;
    var row = ev.target && ev.target.closest ? ev.target.closest('tr[data-modal-open]') : null;
    if (!row || (ev.target.closest && ev.target.closest('a, button, input, select, form'))) return;
    ev.preventDefault();
    row.click();
  });

  // Auto-open modal on page load if marked (e.g. form validation error or deep-linked ?view=)
  document.querySelectorAll('dialog.modal[data-open-on-load="true"]').forEach(function (dlg) {
    if (typeof dlg.showModal === 'function' && !dlg.open) {
      document.body.classList.add('has-modal-open');
      dlg.showModal();
    }
  });

  // ---- Pet Store Employee Creation Modal Validation (Send Invite Link) --
  function validateEmployeeModal() {
    var empForm = document.getElementById('add-employee-form');
    if (!empForm) return;
    var submitBtn = document.getElementById('create-emp-submit-btn') || empForm.querySelector('button[type="submit"]');
    if (!submitBtn) return;

    var nameInput = empForm.querySelector('input[name="full_name"]');
    var emailInput = empForm.querySelector('input[name="email"]');
    var posSelect = empForm.querySelector('select[name="position"]');
    var chips = empForm.querySelector('[data-role-chips]');
    var usernameInput = empForm.querySelector('input[name="username"]');
    var phoneInput = empForm.querySelector('input[name="phone"]');

    // 1. Employee full name: required, non-empty trimmed string
    var nameVal = nameInput ? nameInput.value.trim() : '';
    var nameValid = nameVal.length > 0;

    // 2. Email address: required, valid email format
    var emailVal = emailInput ? emailInput.value.trim() : '';
    var emailPattern = /^[a-zA-Z0-9.!#$%&'*+/=?^_`{|}~-]+@[a-zA-Z0-9](?:[a-zA-Z0-9-]{0,61}[a-zA-Z0-9])?(?:\.[a-zA-Z0-9](?:[a-zA-Z0-9-]{0,61}[a-zA-Z0-9])?)+$/;
    var emailValid = emailVal.length > 0 && emailPattern.test(emailVal);

    // 3. Default position: required, non-empty selection
    var posVal = posSelect ? posSelect.value.trim() : '';
    var posValid = posVal.length > 0;

    // 4. System roles: at least one system role chip selected
    var roleChips = chips ? chips.querySelectorAll('[data-role-chip]') : [];
    var rolesValid = roleChips.length > 0;

    // 5. Optional username: if entered, 3-60 chars (letters, numbers, _, .)
    var userVal = usernameInput ? usernameInput.value.trim() : '';
    var usernameValid = userVal === '' || /^[a-zA-Z0-9_.]{3,60}$/.test(userVal);

    // 6. Optional phone: if entered, 6-30 chars
    var phoneVal = phoneInput ? phoneInput.value.trim() : '';
    var phoneValid = phoneVal === '' || /^[0-9+()\-\s]{6,30}$/.test(phoneVal);

    var allValid = nameValid && emailValid && posValid && rolesValid && usernameValid && phoneValid;

    if (allValid) {
      submitBtn.removeAttribute('disabled');
      submitBtn.disabled = false;
    } else {
      submitBtn.setAttribute('disabled', 'disabled');
      submitBtn.disabled = true;
    }
  }

  // Prevent double submissions on employee creation form
  var empForm = document.getElementById('add-employee-form');
  if (empForm) {
    empForm.addEventListener('input', validateEmployeeModal);
    empForm.addEventListener('change', validateEmployeeModal);
    empForm.addEventListener('submit', function (ev) {
      if (empForm._submitting) {
        ev.preventDefault();
        return;
      }
      var submitBtn = document.getElementById('create-emp-submit-btn') || empForm.querySelector('button[type="submit"]');
      if (submitBtn) {
        if (submitBtn.disabled) {
          ev.preventDefault();
          return;
        }
        empForm._submitting = true;
        submitBtn.disabled = true;
        submitBtn.setAttribute('data-original-text', submitBtn.textContent);
        submitBtn.textContent = 'Sending Invite Link...';
      }
    });
  }

  // ---- Existing-Customer Direct Assignment Modal (Tabs, Lookup & Validation) --
  function validateAssignExistingModal() {
    var assignForm = document.getElementById('assign-existing-customer-form');
    if (!assignForm) return;
    var submitBtn = document.getElementById('assign-emp-submit-btn') || assignForm.querySelector('button[type="submit"]');
    if (!submitBtn) return;

    var uidInput = document.getElementById('assign-cust-user-id');
    var posSelect = assignForm.querySelector('select[name="position"]');
    var chips = assignForm.querySelector('[data-role-chips]');

    var uidVal = uidInput ? uidInput.value.trim() : '';
    var uidValid = /^[1-9][0-9]*$/.test(uidVal);
    var posValid = posSelect ? posSelect.value.trim().length > 0 : false;
    var roleChips = chips ? chips.querySelectorAll('[data-role-chip]') : [];
    var rolesValid = roleChips.length > 0;

    var allValid = uidValid && posValid && rolesValid;
    if (allValid) {
      submitBtn.removeAttribute('disabled');
      submitBtn.disabled = false;
    } else {
      submitBtn.setAttribute('disabled', 'disabled');
      submitBtn.disabled = true;
    }
  }

  (function initEmployeeModalTabsAndLookup() {
    var modal = document.getElementById('add-employee-modal');
    if (!modal) return;

    var tabButtons = modal.querySelectorAll('[data-emp-modal-tab]');
    tabButtons.forEach(function (btn) {
      btn.addEventListener('click', function () {
        var target = btn.getAttribute('data-emp-modal-tab');
        tabButtons.forEach(function (b) {
          var active = b.getAttribute('data-emp-modal-tab') === target;
          b.classList.toggle('is-active', active);
          b.setAttribute('aria-selected', active ? 'true' : 'false');
        });
        var invitePanel = document.getElementById('emp-panel-invite');
        var assignPanel = document.getElementById('emp-panel-assign');
        if (invitePanel) invitePanel.hidden = (target !== 'invite');
        if (assignPanel) assignPanel.hidden = (target !== 'assign');
        validateEmployeeModal();
        validateAssignExistingModal();
      });
    });

    var assignForm = document.getElementById('assign-existing-customer-form');
    if (!assignForm) return;

    var searchInput = document.getElementById('assign-cust-search');
    var lookupWrap = document.getElementById('assign-cust-lookup-wrap');
    var statusEl = document.getElementById('assign-cust-status');
    var resultsEl = document.getElementById('assign-cust-results');
    var selectedCard = document.getElementById('assign-cust-selected');
    var selectedNameEl = document.getElementById('assign-cust-selected-name');
    var selectedEmailEl = document.getElementById('assign-cust-selected-email');
    var clearBtn = document.getElementById('assign-cust-clear');
    var uidInput = document.getElementById('assign-cust-user-id');
    var nameHidden = document.getElementById('assign-cust-name-hidden');
    var emailHidden = document.getElementById('assign-cust-email-hidden');

    var lookupUrl = searchInput ? (searchInput.getAttribute('data-customer-lookup-url') || '') : '';
    var debounceTimer = null;
    var activeController = null;

    function setStatus(msg) {
      if (statusEl) statusEl.textContent = msg;
    }

    function clearResults() {
      if (!resultsEl) return;
      resultsEl.innerHTML = '';
      resultsEl.hidden = true;
    }

    function selectCustomer(c) {
      if (!c || !uidInput) return;
      uidInput.value = String(c.user_account_id);
      if (nameHidden) nameHidden.value = String(c.full_name || '');
      if (emailHidden) emailHidden.value = String(c.email || '');
      if (selectedNameEl) selectedNameEl.textContent = String(c.full_name || ('Account #' + c.user_account_id));
      if (selectedEmailEl) selectedEmailEl.textContent = String(c.email || '');
      if (selectedCard) selectedCard.hidden = false;
      if (lookupWrap) lookupWrap.hidden = true;
      clearResults();
      validateAssignExistingModal();
    }

    if (clearBtn) {
      clearBtn.addEventListener('click', function () {
        if (uidInput) uidInput.value = '';
        if (nameHidden) nameHidden.value = '';
        if (emailHidden) emailHidden.value = '';
        if (selectedCard) selectedCard.hidden = true;
        if (lookupWrap) lookupWrap.hidden = false;
        if (searchInput) {
          searchInput.value = '';
          searchInput.focus();
        }
        clearResults();
        setStatus('Type at least 2 characters to find eligible customer accounts. You must select a result from the list.');
        validateAssignExistingModal();
      });
    }

    if (searchInput && lookupUrl) {
      searchInput.addEventListener('input', function () {
        if (debounceTimer) clearTimeout(debounceTimer);
        if (activeController && typeof activeController.abort === 'function') {
          activeController.abort();
          activeController = null;
        }
        var q = searchInput.value.trim();
        if (q.length < 2) {
          clearResults();
          setStatus('Type at least 2 characters to find eligible customer accounts. You must select a result from the list.');
          return;
        }
        setStatus('Searching eligible customers...');
        debounceTimer = setTimeout(function () {
          var sep = lookupUrl.indexOf('?') === -1 ? '?' : '&';
          var url = lookupUrl + sep + 'q=' + encodeURIComponent(q);
          var opts = { headers: { 'Accept': 'application/json' }, credentials: 'same-origin' };
          if (typeof AbortController === 'function') {
            activeController = new AbortController();
            opts.signal = activeController.signal;
          }
          fetch(url, opts)
            .then(function (resp) {
              return resp.json().catch(function () { return null; }).then(function (data) {
                return { status: resp.status, ok: resp.ok, data: data };
              });
            })
            .then(function (res) {
              activeController = null;
              if (!res.ok || !res.data || !res.data.ok) {
                clearResults();
                var errMsg = (res.data && res.data.error)
                  ? String(res.data.error)
                  : (res.status === 429 ? 'Too many searches. Please wait a moment and try again.' : 'Unable to search customer accounts right now.');
                setStatus(errMsg);
                return;
              }
              var list = Array.isArray(res.data.customers) ? res.data.customers : [];
              if (!list.length) {
                clearResults();
                setStatus('No eligible existing customer accounts matched your search.');
                return;
              }
              if (resultsEl) {
                resultsEl.innerHTML = '';
                list.forEach(function (cust) {
                  var itemBtn = document.createElement('button');
                  itemBtn.type = 'button';
                  itemBtn.className = 'customer-lookup-option';
                  itemBtn.setAttribute('role', 'option');
                  var title = document.createElement('strong');
                  title.textContent = String(cust.full_name || '');
                  var sub = document.createElement('span');
                  sub.textContent = String(cust.email || '');
                  itemBtn.appendChild(title);
                  itemBtn.appendChild(sub);
                  itemBtn.addEventListener('click', function () {
                    selectCustomer(cust);
                  });
                  resultsEl.appendChild(itemBtn);
                });
                resultsEl.hidden = false;
              }
              setStatus(list.length === 1 ? '1 eligible customer found. Select to continue.' : list.length + ' eligible customers found. Select one to continue.');
            })
            .catch(function (err) {
              if (err && err.name === 'AbortError') return;
              clearResults();
              setStatus('Unable to search customer accounts right now.');
            });
        }, 250);
      });
    }

    assignForm.addEventListener('input', validateAssignExistingModal);
    assignForm.addEventListener('change', validateAssignExistingModal);
    assignForm.addEventListener('submit', function (ev) {
      if (assignForm._submitting) {
        ev.preventDefault();
        return;
      }
      var submitBtn = document.getElementById('assign-emp-submit-btn') || assignForm.querySelector('button[type="submit"]');
      if (submitBtn) {
        if (submitBtn.disabled) {
          ev.preventDefault();
          return;
        }
        assignForm._submitting = true;
        submitBtn.disabled = true;
        submitBtn.setAttribute('data-original-text', submitBtn.textContent);
        submitBtn.textContent = 'Assigning Employee Access...';
      }
    });

    validateAssignExistingModal();
  })();

  bindDialogModalsIn(document);

  // ---- Add Role picker (employee invitation & existing-customer assignment) --
  var sharedRoleDlg = document.getElementById('role-modal');
  if (sharedRoleDlg && !sharedRoleDlg._rolePickerBound) {
    sharedRoleDlg._rolePickerBound = true;
    sharedRoleDlg.querySelectorAll('[data-role-option]').forEach(function (o) {
      o.addEventListener('click', function () {
        if (sharedRoleDlg._activeRolePicker) {
          sharedRoleDlg._activeRolePicker.addChip(o.getAttribute('data-role-option'), false);
          sharedRoleDlg._activeRolePicker.sync();
        }
        sharedRoleDlg.close();
      });
    });
  }

  document.querySelectorAll('[data-role-picker]').forEach(function (root) {
    var addBtn = root.querySelector('[data-role-add]');
    var dlg = root.querySelector('#role-modal') || sharedRoleDlg;
    var chips = root.querySelector('[data-role-chips]');
    var emptyHint = root.querySelector('[data-role-empty]');
    var posSelect = root.querySelector('select[name="position"]');
    if (!chips) return;

    var posRoles = {};
    if (posSelect && posSelect.getAttribute('data-position-roles')) {
      try {
        posRoles = JSON.parse(posSelect.getAttribute('data-position-roles') || '{}');
      } catch (e) {
        posRoles = {};
      }
    }

    function selected() {
      return Array.prototype.map.call(chips.querySelectorAll('[data-role-chip]'), function (c) {
        return c.getAttribute('data-role-chip');
      });
    }
    function sync() {
      var sel = selected();
      if (dlg && (!dlg._activeRolePicker || dlg._activeRolePicker === pickerApi)) {
        dlg.querySelectorAll('[data-role-option]').forEach(function (o) {
          o.disabled = sel.indexOf(o.getAttribute('data-role-option')) !== -1;
        });
      }
      if (emptyHint) emptyHint.hidden = sel.length > 0;
      validateEmployeeModal();
      validateAssignExistingModal();
    }
    function addChip(name, isAuto) {
      if (selected().indexOf(name) !== -1) {
        var existing = chips.querySelector('[data-role-chip="' + name + '"]');
        if (existing && isAuto) {
          existing.setAttribute('data-role-auto', 'true');
        }
        return;
      }
      var chip = document.createElement('span');
      chip.className = 'role-item' + (isAuto ? ' is-auto-role' : '');
      chip.setAttribute('data-role-chip', name);
      if (isAuto) {
        chip.setAttribute('data-role-auto', 'true');
      }
      var input = document.createElement('input');
      input.type = 'hidden';
      input.name = 'roles[]';
      input.value = name;
      var label = document.createElement('span');
      label.textContent = name;
      var rm = document.createElement('button');
      rm.type = 'button';
      rm.className = 'role-item-remove';
      rm.setAttribute('data-role-remove', '');
      rm.setAttribute('aria-label', 'Remove role ' + name);
      rm.innerHTML = '&times;';
      chip.appendChild(input);
      chip.appendChild(label);
      chip.appendChild(rm);
      chips.appendChild(chip);
    }

    var pickerApi = {
      addChip: addChip,
      sync: sync
    };

    function updateAutoRole(isInitial) {
      if (!posSelect) return;
      var currentPos = posSelect.value;
      var rawTarget = posRoles[currentPos] || null;
      var targetRoles = Array.isArray(rawTarget) ? rawTarget : (rawTarget ? [rawTarget] : []);

      // If position changed, remove previous auto-assigned chips that are not in targetRoles
      var prevAutoChips = chips.querySelectorAll('[data-role-auto="true"]');
      prevAutoChips.forEach(function (prevChip) {
        var prevRole = prevChip.getAttribute('data-role-chip');
        if (targetRoles.indexOf(prevRole) === -1) {
          prevChip.remove();
        }
      });

      // Add new auto-assigned role chips if defined
      targetRoles.forEach(function (roleName) {
        var existing = chips.querySelector('[data-role-chip="' + roleName + '"]');
        if (!existing) {
          addChip(roleName, true);
        } else {
          existing.setAttribute('data-role-auto', 'true');
        }
      });
      sync();
    }

    if (posSelect) {
      posSelect.addEventListener('change', function () {
        updateAutoRole(false);
      });
      // Initial sync on load if position is selected but auto role not yet assigned
      if (posSelect.value && !chips.querySelector('[data-role-auto="true"]')) {
        updateAutoRole(true);
      }
    }

    if (addBtn && dlg) {
      addBtn.addEventListener('click', function () {
        dlg._activeRolePicker = pickerApi;
        sync();
        if (typeof dlg.showModal === 'function') {
          dlg._triggerBtn = addBtn;
          document.body.classList.add('has-modal-open');
          dlg.showModal();
          var closeBtn = dlg.querySelector('[data-modal-close]');
          if (closeBtn && typeof closeBtn.focus === 'function') {
            setTimeout(function () { closeBtn.focus(); }, 40);
          }
        }
      });
    }

    chips.addEventListener('click', function (ev) {
      var rm = ev.target.closest('[data-role-remove]');
      if (!rm) return;
      var chip = rm.closest('[data-role-chip]');
      if (chip) chip.remove();
      sync();
    });
    sync();
    validateEmployeeModal();
    validateAssignExistingModal();
  });

  // ---- Collapsible role cards (Pet Store Roles & Permissions) ----------
  function toggleRoleCard(card, btn) {
    if (!card) return;
    if (!btn) btn = card.querySelector('[data-role-toggle]');

    var isExpanding = !card.classList.contains('is-expanded');
    var chevron = card.querySelector('.role-card-chevron');

    // 1. Set ARIA state immediately
    if (btn) {
      btn.setAttribute('aria-expanded', isExpanding ? 'true' : 'false');
      var label = btn.getAttribute('aria-label') || '';
      btn.setAttribute('aria-label', isExpanding ? label.replace(/Show/i, 'Hide') : label.replace(/Hide/i, 'Show'));
    }

    // 2. Rotate chevron explicitly
    if (chevron) {
      chevron.style.transform = isExpanding ? 'rotate(180deg)' : 'rotate(0deg)';
    }

    // 3. Toggle expanded class on card
    card.classList.toggle('is-expanded', isExpanding);
  }

  // Delegated click listener so clicks on the toggle button, the chevron SVG, or the card toggle reliably
  document.addEventListener('click', function (ev) {
    var toggle = ev.target.closest('[data-role-toggle]');
    if (toggle) {
      var card = toggle.closest('[data-role-card]');
      if (card) {
        ev.preventDefault();
        toggleRoleCard(card, toggle);
      }
      return;
    }

    // Clicking anywhere on the role card outside interactive form elements also toggles
    var card = ev.target.closest('[data-role-card]');
    if (card && !ev.target.closest('a, button, input, select, textarea, label, form, .status, .meta-label, code')) {
      var btn = card.querySelector('[data-role-toggle]');
      if (btn) {
        toggleRoleCard(card, btn);
      }
    }
  });

  // ---- Active Navigation Indicators (Section 8: Topbar & Admin Subnav) ---
  function initActiveNavIndicators() {
    var navConfigs = [
      {
        container: document.querySelector('.topbar nav'),
        storageKey: 'vetgrpet_topbar_active_rect',
        isCurrent: function (link, pathname) {
          if (link.classList.contains('is-current')) return true;
          var linkPath = link.getAttribute('href');
          if (!linkPath || linkPath.startsWith('#') || linkPath.startsWith('javascript:')) return false;
          linkPath = linkPath.split('?')[0].replace(/\/+$/, '') || '/';
          var cleanCurrent = pathname.split('?')[0].replace(/\/+$/, '') || '/';
          if (linkPath === '/workspace' && (cleanCurrent.startsWith('/sysadmin') || cleanCurrent.startsWith('/manager') || cleanCurrent.startsWith('/system-admin') || cleanCurrent.startsWith('/super-admin') || cleanCurrent.startsWith('/workspace'))) {
            return true;
          }
          if (linkPath === cleanCurrent) return true;
          if (linkPath === '/' || linkPath === '/system-admin' || linkPath === '/super-admin' || linkPath === '/sysadmin' || linkPath === '/workspace' || linkPath === '/manager') {
            return false;
          }
          if (cleanCurrent.startsWith(linkPath + '/')) return true;
          return false;
        },
        activeClass: 'is-current'
      }
    ];

    var isReload = false;
    try {
      var navEntry = performance.getEntriesByType && performance.getEntriesByType('navigation')[0];
      if (navEntry && navEntry.type === 'reload') {
        isReload = true;
      } else if (window.performance && window.performance.navigation && window.performance.navigation.type === 1) {
        isReload = true;
      }
    } catch (e) { }

    navConfigs.forEach(function (cfg) {
      var container = cfg.container;
      if (!container) return;

      container.classList.add('has-nav-indicator');

      var indicator = container.querySelector('.nav-active-indicator');
      if (!indicator) {
        indicator = document.createElement('span');
        indicator.className = 'nav-active-indicator';
        indicator.setAttribute('aria-hidden', 'true');
        container.appendChild(indicator);
      }

      function updateActiveItem(clickedLink) {
        var links = Array.from(container.querySelectorAll('a'));
        var currentPath = window.location.pathname;
        var activeLink = clickedLink || null;

        if (!activeLink) {
          // 1. Check if server-rendered active class is present
          for (var i = 0; i < links.length; i++) {
            if (links[i].classList.contains(cfg.activeClass)) {
              activeLink = links[i];
              break;
            }
          }
        }

        if (!activeLink) {
          // 2. Exact match on URL path
          var cleanCurrent = currentPath.split('?')[0].replace(/\/+$/, '') || '/';
          for (var i = 0; i < links.length; i++) {
            var href = links[i].getAttribute('href');
            if (!href || href.startsWith('#') || href.startsWith('javascript:')) continue;
            var cleanHref = href.split('?')[0].replace(/\/+$/, '') || '/';
            if (cleanHref === cleanCurrent) {
              activeLink = links[i];
              break;
            }
          }
        }

        if (!activeLink) {
          // 3. Longest prefix match (excluding root dashboards unless exact)
          var bestMatch = null;
          var bestLen = 0;
          var cleanCurrent = currentPath.split('?')[0].replace(/\/+$/, '') || '/';
          for (var i = 0; i < links.length; i++) {
            var href = links[i].getAttribute('href');
            if (!href || href.startsWith('#') || href.startsWith('javascript:')) continue;
            var cleanHref = href.split('?')[0].replace(/\/+$/, '') || '/';
            if (cleanHref === '/' || cleanHref === '/system-admin' || cleanHref === '/super-admin' || cleanHref === '/sysadmin' || cleanHref === '/workspace' || cleanHref === '/manager') {
              continue;
            }
            if ((cleanCurrent === cleanHref || cleanCurrent.startsWith(cleanHref + '/')) && cleanHref.length > bestLen) {
              bestMatch = links[i];
              bestLen = cleanHref.length;
            }
          }
          if (bestMatch) {
            activeLink = bestMatch;
          }
        }

        if (!activeLink) {
          for (var i = 0; i < links.length; i++) {
            if (cfg.isCurrent(links[i], currentPath)) {
              activeLink = links[i];
              break;
            }
          }
        }

        if (!activeLink && links.length > 0 && links[0].classList.contains(cfg.activeClass)) {
          activeLink = links[0];
        }

        links.forEach(function (lnk) {
          if (lnk === activeLink) {
            lnk.classList.add(cfg.activeClass);
          } else {
            lnk.classList.remove(cfg.activeClass);
          }
        });

        if (!activeLink) {
          indicator.style.opacity = '0';
          return;
        }

        var navRect = container.getBoundingClientRect();
        var linkRect = activeLink.getBoundingClientRect();
        var targetLeft = linkRect.left - navRect.left + container.scrollLeft + 6;
        var targetWidth = Math.max(14, linkRect.width - 12);

        var prevStored = null;
        try {
          var raw = sessionStorage.getItem(cfg.storageKey);
          if (raw) prevStored = JSON.parse(raw);
        } catch (e) { }

        var hadTransition = prevStored && (Date.now() - prevStored.time < 4000) && prevStored.path !== currentPath;

        if (isReload) {
          indicator.style.transition = 'none';
          indicator.style.left = targetLeft + 'px';
          indicator.style.width = targetWidth + 'px';
          indicator.style.opacity = '1';
        } else if (hadTransition && !reducedMotion) {
          indicator.style.transition = 'none';
          indicator.style.left = prevStored.left + 'px';
          indicator.style.width = prevStored.width + 'px';
          indicator.style.opacity = '1';

          requestAnimationFrame(function () {
            requestAnimationFrame(function () {
              indicator.style.transition = 'left 240ms cubic-bezier(0.23, 1, 0.32, 1), width 240ms cubic-bezier(0.23, 1, 0.32, 1), opacity 180ms ease';
              indicator.style.left = targetLeft + 'px';
              indicator.style.width = targetWidth + 'px';
            });
          });
          try { sessionStorage.removeItem(cfg.storageKey); } catch (e) { }
        } else if (!reducedMotion && !prevStored) {
          var center = targetLeft + (targetWidth / 2);
          indicator.style.transition = 'none';
          indicator.style.left = center + 'px';
          indicator.style.width = '0px';
          indicator.style.opacity = '0';

          requestAnimationFrame(function () {
            requestAnimationFrame(function () {
              indicator.style.transition = 'left 220ms cubic-bezier(0.23, 1, 0.32, 1), width 220ms cubic-bezier(0.23, 1, 0.32, 1), opacity 180ms ease';
              indicator.style.left = targetLeft + 'px';
              indicator.style.width = targetWidth + 'px';
              indicator.style.opacity = '1';
            });
          });
        } else {
          indicator.style.transition = 'left 220ms cubic-bezier(0.23, 1, 0.32, 1), width 220ms cubic-bezier(0.23, 1, 0.32, 1), opacity 180ms ease';
          indicator.style.left = targetLeft + 'px';
          indicator.style.width = targetWidth + 'px';
          indicator.style.opacity = '1';
        }

        try {
          sessionStorage.setItem(cfg.storageKey, JSON.stringify({
            left: targetLeft,
            width: targetWidth,
            path: currentPath,
            time: Date.now()
          }));
        } catch (e) { }
      }

      container.addEventListener('click', function (ev) {
        var link = ev.target.closest('a');
        if (!link || !container.contains(link)) return;
        var href = link.getAttribute('href');
        if (!href || href.startsWith('#') || href.startsWith('javascript:')) return;

        var navRect = container.getBoundingClientRect();
        var linkRect = link.getBoundingClientRect();
        var targetLeft = linkRect.left - navRect.left + container.scrollLeft + 6;
        var targetWidth = Math.max(14, linkRect.width - 12);

        try {
          sessionStorage.setItem(cfg.storageKey, JSON.stringify({
            left: targetLeft,
            width: targetWidth,
            path: window.location.pathname,
            time: Date.now()
          }));
        } catch (e) { }

        indicator.style.transition = 'left 220ms cubic-bezier(0.23, 1, 0.32, 1), width 220ms cubic-bezier(0.23, 1, 0.32, 1), opacity 180ms ease';
        indicator.style.left = targetLeft + 'px';
        indicator.style.width = targetWidth + 'px';
        indicator.style.opacity = '1';

        var links = Array.from(container.querySelectorAll('a'));
        links.forEach(function (l) {
          if (l === link) l.classList.add(cfg.activeClass);
          else l.classList.remove(cfg.activeClass);
        });
      });

      updateActiveItem();

      window.addEventListener('popstate', function () {
        updateActiveItem();
      });
      window.addEventListener('pageshow', function () {
        updateActiveItem();
      });

      var resizeTimer;
      window.addEventListener('resize', function () {
        clearTimeout(resizeTimer);
        resizeTimer = setTimeout(function () {
          updateActiveItem();
        }, 60);
      });
    });
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', initActiveNavIndicators);
  } else {
    initActiveNavIndicators();
  }

  // ---- Compact Mobile Navigation Drawer Toggle (<= 768px) ---------------
  var mobileNavToggle = document.getElementById('mobile-nav-toggle');
  var topbarEl = document.querySelector('[data-topbar]') || document.querySelector('.topbar');
  var mainNavEl = document.getElementById('main-nav');
  if (mobileNavToggle && topbarEl && mainNavEl) {
    function setMobileNavOpen(open) {
      topbarEl.classList.toggle('is-nav-open', open);
      mobileNavToggle.setAttribute('aria-expanded', open ? 'true' : 'false');
      mobileNavToggle.setAttribute('aria-label', open ? 'Hide additional pages' : 'Show more pages');
    }

    mobileNavToggle.addEventListener('click', function (ev) {
      ev.stopPropagation();
      var isOpen = topbarEl.classList.contains('is-nav-open');
      setMobileNavOpen(!isOpen);
    });

    mainNavEl.addEventListener('click', function (ev) {
      if (ev.target.closest('a[href]')) {
        setMobileNavOpen(false);
      }
    });

    document.addEventListener('click', function (ev) {
      if (topbarEl.classList.contains('is-nav-open') && !topbarEl.contains(ev.target)) {
        setMobileNavOpen(false);
      }
    });

    document.addEventListener('keydown', function (ev) {
      if (ev.key === 'Escape' && topbarEl.classList.contains('is-nav-open')) {
        setMobileNavOpen(false);
        mobileNavToggle.focus();
      }
    });

    window.addEventListener('resize', function () {
      if (window.innerWidth > 768 && topbarEl.classList.contains('is-nav-open')) {
        setMobileNavOpen(false);
      }
    });
  }

  // ---- Full-Height Living Woodland & Animated Pet World Engine ----------
  var sceneFigures = document.querySelectorAll('[data-scene-target]');
  var mobileAnimalFigures = document.querySelectorAll('[data-mobile-animal]');
  var sceneSections = document.querySelectorAll('[data-scene]');

  // Helper: Build exact SVG transform around an explicit (cx, cy) pivot point in SVG user-space
  function svgTransform(cx, cy, tx, ty, deg, sx, sy) {
    tx = tx || 0;
    ty = ty || 0;
    deg = deg || 0;
    sx = sx === undefined ? 1 : sx;
    sy = sy === undefined ? sx : sy;
    return (
      'translate(' + (cx + tx).toFixed(2) + ' ' + (cy + ty).toFixed(2) + ') ' +
      'rotate(' + deg.toFixed(2) + ') ' +
      'scale(' + sx.toFixed(3) + ' ' + sy.toFixed(3) + ') ' +
      'translate(' + (-cx).toFixed(2) + ' ' + (-cy).toFixed(2) + ')'
    );
  }

  function parsePivot(el, fallbackX, fallbackY) {
    if (!el) return [fallbackX, fallbackY];
    var raw = el.getAttribute('data-pivot');
    if (!raw) return [fallbackX, fallbackY];
    var parts = raw.trim().split(/\s+/);
    return [parseFloat(parts[0]) || fallbackX, parseFloat(parts[1]) || fallbackY];
  }

  function setSvgPartTransform(el, tx, ty, deg, sx, sy) {
    if (!el) return;
    if (!el._pivot) {
      el._pivot = parsePivot(el, 140, 280);
    }
    el.setAttribute('transform', svgTransform(el._pivot[0], el._pivot[1], tx, ty, deg, sx, sy));
  }

  function setDialogueState(el, alpha, tx, ty, scale) {
    if (!el) return;
    var clamped = Math.max(0, Math.min(1, alpha));
    el.setAttribute('opacity', clamped.toFixed(3));
    el.style.opacity = clamped.toFixed(3);
    setSvgPartTransform(el, tx || 0, ty || 0, 0, scale || 1, scale || 1);
  }

  function animateScenicEntry() {
    sceneFigures.forEach(function (fig) {
      if (!fig.classList.contains('is-active') || typeof fig.animate !== 'function') return;
      var isLeft = !!fig.closest('[data-scenic-rail="left"]');
      var xOffset = isLeft ? '-18px' : '18px';
      var canopy = fig.querySelector('.scenic-canopy');
      var character = fig.querySelector('.scenic-character');
      var undergrowth = fig.querySelector('.scenic-undergrowth');

      if (canopy && typeof canopy.animate === 'function') {
        canopy.animate(
          [
            { opacity: 0.15, transform: 'translate3d(' + xOffset + ', -18px, 0) scale(0.94)' },
            { opacity: 1, transform: 'translate3d(0, 0, 0) scale(1)' }
          ],
          { duration: 280, easing: 'cubic-bezier(0.23, 1, 0.32, 1)', fill: 'both' }
        );
      }
      if (character && typeof character.animate === 'function') {
        character.animate(
          [
            { opacity: 0.15, transform: 'translate3d(' + xOffset + ', 16px, 0) scale(0.92)' },
            { opacity: 1, transform: 'translate3d(0, 0, 0) scale(1)' }
          ],
          { duration: 300, delay: 25, easing: 'cubic-bezier(0.23, 1, 0.32, 1)', fill: 'both' }
        );
      }
      if (undergrowth && typeof undergrowth.animate === 'function') {
        undergrowth.animate(
          [
            { opacity: 0.15, transform: 'translate3d(' + xOffset + ', 20px, 0) scale(0.94)' },
            { opacity: 1, transform: 'translate3d(0, 0, 0) scale(1)' }
          ],
          { duration: 300, delay: 50, easing: 'cubic-bezier(0.23, 1, 0.32, 1)', fill: 'both' }
        );
      }
    });
  }

  if (sceneFigures.length > 0 || mobileAnimalFigures.length > 0) {
    document.body.classList.add('js-pet-world-ready');

    // Animate the 2 active animals and their woodland props on initial page arrival
    animateScenicEntry();

    window.addEventListener('pageshow', function (ev) {
      document.body.classList.remove('is-page-switching');
      if (ev.persisted) {
        animateScenicEntry();
      }
    });

    // Smoothly animate animals, foliage, and main content when navigating between full pages
    document.querySelectorAll('a[href^="/"]').forEach(function (link) {
      link.addEventListener('click', function (ev) {
        if (
          ev.defaultPrevented ||
          ev.button !== 0 ||
          ev.metaKey ||
          ev.ctrlKey ||
          ev.shiftKey ||
          ev.altKey ||
          link.target === '_blank' ||
          link.hasAttribute('download') ||
          link.hasAttribute('data-async-link') ||
          link.hasAttribute('data-async-reset') ||
          link.closest('[data-async-region]') ||
          link.closest('nav.pagination-centered, nav.pagination, .pagination-bar, nav[aria-label*="paginat" i], nav[aria-label*="pages" i]') ||
          link.classList.contains('pagination-prev') ||
          link.classList.contains('pagination-next')
        ) {
          return;
        }
        var href = link.getAttribute('href') || '';
        if (href.indexOf('#') !== -1 && href.split('#')[0] === window.location.pathname) {
          return;
        }
        document.body.classList.add('is-page-switching');
      });
    });

    // ---- Build Per-Animal Articulated Rigs & Independent State Machines ----
    var rigs = {};
    var mobileRigs = {};
    var mobileCompanionMq = window.matchMedia ? window.matchMedia('(max-width: 480px)') : null;

    function buildAnimalRig(fig, index, isMobile) {
      var parts = {};
      fig.querySelectorAll('[data-part]').forEach(function (p) {
        parts[p.getAttribute('data-part')] = p;
      });
      var nowInit = performance.now();
      return {
        el: fig,
        parts: parts,
        isMobile: !!isMobile,
        phase: index * 1.37,
        // Independent blink state machine for each animal
        blinkStart: 0,
        blinkDuration: 165,
        doubleBlink: false,
        nextBlinkAt: nowInit + 900 + index * 520 + Math.random() * 1800,
        // Independent behavior action state machine (panting, barking, meowing/purring, ear perks, chirping, gnawing)
        actionType: 'idle',
        actionStart: 0,
        actionDuration: 0,
        nextActionAt: isMobile ? (nowInit + 650) : (nowInit + 700 + index * 480 + Math.random() * 1400),
        cycleCount: 0
      };
    }

    sceneFigures.forEach(function (fig, index) {
      var name = fig.getAttribute('data-animal') || ('animal-' + index);
      rigs[name] = buildAnimalRig(fig, index, false);
    });

    mobileAnimalFigures.forEach(function (fig, index) {
      var name = fig.getAttribute('data-mobile-animal') || ('mobile-animal-' + index);
      var rig = buildAnimalRig(fig, index + 10, true);
      if (name === 'clover') {
        rig.actionType = 'gnawing';
        rig.actionStart = performance.now();
        rig.actionDuration = 2200;
      }
      mobileRigs[name] = rig;
    });

    // Helper: Update natural blinking (scales eyes & shows fur-colored eyelids during blink)
    function updateAnimalBlink(rig, now) {
      var eyes = rig.parts['eyes'];
      var eyelids = rig.parts['eyelids'];
      if (!eyes) return;

      if (now >= rig.nextBlinkAt && rig.blinkStart === 0) {
        rig.blinkStart = now;
        rig.doubleBlink = Math.random() < 0.28;
        rig.blinkDuration = rig.doubleBlink ? 340 : 165;
      }

      var blinkClosed = 0;
      if (rig.blinkStart > 0) {
        var elapsed = now - rig.blinkStart;
        if (elapsed >= rig.blinkDuration) {
          rig.blinkStart = 0;
          rig.nextBlinkAt = now + 2200 + Math.random() * 3200;
        } else if (!rig.doubleBlink) {
          var p = elapsed / rig.blinkDuration;
          blinkClosed = Math.sin(p * Math.PI);
        } else {
          // Two quick blinks in a row
          var p2 = (elapsed / rig.blinkDuration) * 2;
          blinkClosed = Math.sin((p2 % 1) * Math.PI);
        }
      }

      // Purring cat half-closes eyelids contentedly
      if (rig.extraEyelidClosure && rig.extraEyelidClosure > blinkClosed) {
        blinkClosed = rig.extraEyelidClosure;
      }

      var sy = Math.max(0.08, 1 - blinkClosed * 0.92);
      setSvgPartTransform(eyes, 0, 0, 0, 1, sy);
      if (eyelids) {
        var lidAlpha = blinkClosed > 0.35 ? Math.min(1, (blinkClosed - 0.35) / 0.45) : 0;
        eyelids.setAttribute('opacity', lidAlpha.toFixed(3));
      }
    }

    // Helper: Animate surrounding branches, leaves, vines, ferns, bubbles & hearts
    function updateWoodlandFoliage(rig, t) {
      var ph = rig.phase;
      var branch = rig.parts['branch'];
      var leaves = rig.parts['leaves'];
      var vine = rig.parts['vine'];
      var fern = rig.parts['fern'];
      var bubbles = rig.parts['bubbles'];
      var heart = rig.parts['heart'];

      if (branch) {
        setSvgPartTransform(branch, 0, Math.sin(t * 1.1 + ph) * 2.2, Math.sin(t * 0.9 + ph) * 1.8, 1, 1);
      }
      if (leaves) {
        setSvgPartTransform(leaves, 0, 0, Math.sin(t * 2.1 + ph) * 4.5, 1 + Math.sin(t * 1.7 + ph) * 0.025, 1);
      }
      if (vine) {
        setSvgPartTransform(vine, 0, 0, Math.sin(t * 1.5 + ph) * 3.8, 1, 1);
      }
      if (fern) {
        setSvgPartTransform(fern, 0, Math.cos(t * 1.3 + ph) * -1.8, Math.sin(t * 1.4 + ph) * 3.4, 1, 1);
      }
      if (bubbles) {
        setSvgPartTransform(bubbles, Math.sin(t * 1.6 + ph) * 3.5, Math.sin(t * 1.9 + ph) * -8.5, 0, 1 + Math.sin(t * 2.2) * 0.05);
      }
      if (heart) {
        var hs = 1 + Math.sin(t * 2.8 + ph) * 0.12;
        setSvgPartTransform(heart, Math.sin(t * 1.5) * 2, Math.sin(t * 2.2) * -6.5, Math.sin(t * 1.8) * 5, hs, hs);
      }
    }

    // Main 60fps Living Pet World Animation Loop
    function tickPetWorld(now) {
      var t = now * 0.001;

      // 1. DOG 1: SUNNY (Golden Retriever — Continuous Breathing + Alternating Open-Mouth Panting & Barking with Temporary "Woof! ♪")
      var sunny = rigs['sunny'];
      if (sunny) {
        updateWoodlandFoliage(sunny, t);

        if (sunny.actionType === 'idle' && now >= sunny.nextActionAt) {
          sunny.cycleCount += 1;
          sunny.actionType = sunny.cycleCount % 2 === 1 ? 'panting' : 'barking';
          sunny.actionStart = now;
          sunny.actionDuration = sunny.actionType === 'panting' ? (2400 + Math.random() * 1100) : 1450;
        } else if (sunny.actionType !== 'idle' && now - sunny.actionStart >= sunny.actionDuration) {
          sunny.actionType = 'idle';
          sunny.nextActionAt = now + 2400 + Math.random() * 2400;
        }

        var isPanting = sunny.actionType === 'panting';
        var isSunnyBarking = sunny.actionType === 'barking';
        var pantEnv = 0;
        var sunnyBarkOpen = 0;
        var sunnyBarkBubbleAlpha = 0;
        var sunnyBarkBubbleY = 8;
        var sunnyBarkBubbleScale = 0.9;

        if (isPanting) {
          var pElapsed = now - sunny.actionStart;
          var fadeIn = Math.min(1, pElapsed / 260);
          var fadeOut = Math.min(1, (sunny.actionDuration - pElapsed) / 280);
          pantEnv = Math.max(0, Math.min(fadeIn, fadeOut));
        } else if (isSunnyBarking) {
          var sbElapsed = now - sunny.actionStart;
          var sbPulse1 = sbElapsed >= 60 && sbElapsed <= 440 ? Math.sin(((sbElapsed - 60) / 380) * Math.PI) : 0;
          var sbPulse2 = sbElapsed >= 540 && sbElapsed <= 960 ? Math.sin(((sbElapsed - 540) / 420) * Math.PI) : 0;
          sunnyBarkOpen = Math.max(sbPulse1, sbPulse2);

          var sbIn = Math.min(1, sbElapsed / 180);
          var sbOut = Math.min(1, (sunny.actionDuration - sbElapsed) / 240);
          sunnyBarkBubbleAlpha = Math.max(0, Math.min(sbIn, sbOut));
          sunnyBarkBubbleY = (1 - sunnyBarkBubbleAlpha) * 8 - sunnyBarkOpen * 3.5;
          sunnyBarkBubbleScale = 0.92 + sunnyBarkBubbleAlpha * 0.08 + sunnyBarkOpen * 0.05;
        }

        // Chest & ribcage visibly expands and contracts (faster while panting)
        var breatheWave = Math.sin(t * (isPanting ? 4.2 : 2.35));
        var chestSx = 1 + breatheWave * 0.048 + pantEnv * 0.015 + sunnyBarkOpen * 0.025;
        var chestSy = 1 + breatheWave * 0.056 + pantEnv * 0.018 + sunnyBarkOpen * 0.03;
        setSvgPartTransform(sunny.parts['chest'], 0, -breatheWave * 2.8, 0, chestSx, chestSy);

        // Head subtly bobs with breath or tilts up when barking; ears perk
        var headBobY = -breatheWave * 2.4 + Math.sin(t * 1.5) * 1.2 - sunnyBarkOpen * 6.5;
        var headRot = Math.sin(t * 1.2) * 1.6 - sunnyBarkOpen * 6.0;
        setSvgPartTransform(sunny.parts['head'], 0, headBobY, headRot, 1, 1);
        setSvgPartTransform(sunny.parts['ear-l'], 0, 0, Math.sin(t * 1.8) * 4.5 - pantEnv * 3 - sunnyBarkOpen * 9, 1, 1);
        setSvgPartTransform(sunny.parts['ear-r'], 0, 0, -Math.sin(t * 1.8 + 0.4) * 4.5 + pantEnv * 3 + sunnyBarkOpen * 9, 1, 1);

        // Happy plume tail wag
        setSvgPartTransform(sunny.parts['tail'], 0, 0, Math.sin(t * (isSunnyBarking ? 7.5 : 3.8)) * 12, 1, 1);

        // Panting jaw & moving tongue OR barking jaw opening/closing
        var pantBob = (Math.sin(t * 16.5) + 1) * 0.5;
        var jawOpen = Math.max(0.22 + pantEnv * (0.68 + pantBob * 0.35), sunnyBarkOpen * 1.25);
        var jawY = pantEnv * (1.8 + pantBob * 2.2) + sunnyBarkOpen * 2.5;
        setSvgPartTransform(sunny.parts['jaw'], 0, jawY, 0, 1, jawOpen);
        setSvgPartTransform(
          sunny.parts['tongue'],
          Math.sin(t * 8.2) * 0.8 * pantEnv,
          pantEnv * pantBob * 3.2,
          0,
          1,
          0.5 + pantEnv * (0.5 + pantBob * 0.35) + sunnyBarkOpen * 0.35
        );

        setDialogueState(sunny.parts['dialogue-bark'], sunnyBarkBubbleAlpha, 0, sunnyBarkBubbleY, sunnyBarkBubbleScale);
        updateAnimalBlink(sunny, now);
      }

      // 2. DOG 2: BELLA (Groomed Poodle — Subtle Idle + Barking Jaw & Head + Temporary "Woof! ♪" Bubble)
      var bella = rigs['bella'];
      if (bella) {
        updateWoodlandFoliage(bella, t);

        if (bella.actionType === 'idle' && now >= bella.nextActionAt) {
          bella.actionType = 'barking';
          bella.actionStart = now;
          bella.actionDuration = 1450;
        } else if (bella.actionType === 'barking' && now - bella.actionStart >= bella.actionDuration) {
          bella.actionType = 'idle';
          bella.nextActionAt = now + 3400 + Math.random() * 2800;
        }

        // Continuous idle chest breathing & pom-pom tail wagging
        var bellaBreathe = Math.sin(t * 2.5 + 1.1);
        setSvgPartTransform(bella.parts['chest'], 0, -bellaBreathe * 2.2, 0, 1 + bellaBreathe * 0.038, 1 + bellaBreathe * 0.044);
        setSvgPartTransform(bella.parts['tail'], 0, 0, Math.sin(t * 4.4) * 13, 1, 1);

        var barkOpen = 0;
        var barkHeadY = -bellaBreathe * 1.8;
        var barkHeadRot = Math.sin(t * 1.4) * 1.4;
        var earBounce = Math.sin(t * 2.0) * 3;
        var barkBubbleAlpha = 0;
        var barkBubbleY = 8;
        var barkBubbleScale = 0.9;

        if (bella.actionType === 'barking') {
          var bElapsed = now - bella.actionStart;
          // Two energetic barks ("Woof! Woof!") during the 1450ms episode
          var pulse1 = bElapsed >= 60 && bElapsed <= 440 ? Math.sin(((bElapsed - 60) / 380) * Math.PI) : 0;
          var pulse2 = bElapsed >= 540 && bElapsed <= 960 ? Math.sin(((bElapsed - 540) / 420) * Math.PI) : 0;
          barkOpen = Math.max(pulse1, pulse2);

          barkHeadY -= barkOpen * 6.5;
          barkHeadRot -= barkOpen * 6.2;
          earBounce = -barkOpen * 9.5;

          // Temporary dialogue bubble appears ONLY during the active bark event and vanishes afterward
          var bIn = Math.min(1, bElapsed / 180);
          var bOut = Math.min(1, (bella.actionDuration - bElapsed) / 240);
          barkBubbleAlpha = Math.max(0, Math.min(bIn, bOut));
          barkBubbleY = (1 - barkBubbleAlpha) * 8 - barkOpen * 3.5;
          barkBubbleScale = 0.92 + barkBubbleAlpha * 0.08 + barkOpen * 0.05;
        }

        setSvgPartTransform(bella.parts['head'], 0, barkHeadY, barkHeadRot, 1, 1);
        setSvgPartTransform(bella.parts['ear-l'], 0, 0, earBounce, 1, 1);
        setSvgPartTransform(bella.parts['ear-r'], 0, 0, -earBounce, 1, 1);

        if (bella.parts['mouth-closed']) {
          bella.parts['mouth-closed'].setAttribute('opacity', barkOpen > 0.12 ? '0' : '1');
        }
        if (bella.parts['mouth-open']) {
          bella.parts['mouth-open'].setAttribute('opacity', barkOpen > 0.12 ? '1' : '0');
          setSvgPartTransform(bella.parts['mouth-open'], 0, barkOpen * 1.5, 0, 0.85 + barkOpen * 0.3, Math.max(0.2, barkOpen * 1.25));
        }

        setDialogueState(bella.parts['dialogue-bark'], barkBubbleAlpha, 0, barkBubbleY, barkBubbleScale);
        updateAnimalBlink(bella, now);
      }

      // 3. BROWN DOG: COCO (Chestnut Dachshund — Continuous Hip-Pivoted Tail Wagging, Breathing & Blinking)
      var coco = rigs['coco'];
      if (coco) {
        updateWoodlandFoliage(coco, t);

        if (coco.actionType === 'idle' && now >= coco.nextActionAt) {
          coco.actionType = 'happy-wag';
          coco.actionStart = now;
          coco.actionDuration = 2200 + Math.random() * 1400;
        } else if (coco.actionType === 'happy-wag' && now - coco.actionStart >= coco.actionDuration) {
          coco.actionType = 'idle';
          coco.nextActionAt = now + 2600 + Math.random() * 2400;
        }

        var isFastWag = coco.actionType === 'happy-wag';
        // Tail pivots around exact hip attachment (194, 342) without rotating the dog
        var wagSpeed = isFastWag ? 13.5 : 8.2;
        var wagAmp = isFastWag ? 27 : 20;
        var tailAngle = Math.sin(t * wagSpeed) * wagAmp;
        setSvgPartTransform(coco.parts['tail'], 0, 0, tailAngle, 1, 1);

        // Subtle breathing chest & natural head/ear movement
        var cocoBreathe = Math.sin(t * 2.6 + 2.2);
        setSvgPartTransform(coco.parts['chest'], 0, -cocoBreathe * 1.8, 0, 1 + cocoBreathe * 0.034, 1 + cocoBreathe * 0.042);
        setSvgPartTransform(
          coco.parts['head'],
          0,
          -cocoBreathe * 1.6 + Math.sin(t * 1.7) * 1.2,
          Math.sin(t * 1.3) * 1.8 + (isFastWag ? Math.sin(t * 6.5) * 1.5 : 0),
          1,
          1
        );
        setSvgPartTransform(coco.parts['ear-l'], 0, 0, Math.sin(t * 2.4) * 5.5, 1, 1);

        updateAnimalBlink(coco, now);
      }

      // Helper: Shared Luna Silver Tabby animation (desktop rail + mobile reviews companion)
      function animateLunaRig(lunaRig, nowTs, sec) {
        updateWoodlandFoliage(lunaRig, sec);

        if (lunaRig.actionType === 'idle' && nowTs >= lunaRig.nextActionAt) {
          lunaRig.cycleCount += 1;
          lunaRig.actionType = lunaRig.isMobile
            ? (lunaRig.cycleCount % 3 !== 0 ? 'meowing' : 'purring')
            : (lunaRig.cycleCount % 2 === 1 ? 'meowing' : 'purring');
          lunaRig.actionStart = nowTs;
          lunaRig.actionDuration = lunaRig.actionType === 'meowing'
            ? (lunaRig.isMobile ? 1750 : 1500)
            : 2400;
        } else if (lunaRig.actionType !== 'idle' && nowTs - lunaRig.actionStart >= lunaRig.actionDuration) {
          lunaRig.actionType = 'idle';
          lunaRig.nextActionAt = nowTs + (lunaRig.isMobile ? (1800 + Math.random() * 1200) : (3200 + Math.random() * 2800));
        }

        var isMeowing = lunaRig.actionType === 'meowing';
        var isPurring = lunaRig.actionType === 'purring';

        // Continuous swishing ringed tail around (180, 378)
        var tailSwish = Math.sin(sec * 2.1 + 0.5) * 14 + Math.sin(sec * 0.9) * 4;
        setSvgPartTransform(lunaRig.parts['tail'], 0, 0, tailSwish, 1, 1);

        // Breathing & purring chest/body
        var catBreathe = Math.sin(sec * 2.2 + 0.8);
        var purrShimmer = isPurring ? Math.sin(sec * 26) * 0.012 : 0;
        setSvgPartTransform(
          lunaRig.parts['chest'],
          0,
          -catBreathe * 2.2,
          0,
          1 + catBreathe * 0.036 + purrShimmer,
          1 + catBreathe * 0.044 + purrShimmer
        );

        // Ear twitches & whisker movement
        var earTwitchL = Math.sin(sec * 1.7) > 0.82 ? -8 * Math.sin(sec * 9) : Math.sin(sec * 1.3) * 2.5;
        var earTwitchR = Math.sin(sec * 1.9 + 1.2) > 0.82 ? 8 * Math.sin(sec * 9) : -Math.sin(sec * 1.4) * 2.5;
        setSvgPartTransform(lunaRig.parts['ear-l'], 0, 0, earTwitchL, 1, 1);
        setSvgPartTransform(lunaRig.parts['ear-r'], 0, 0, earTwitchR, 1, 1);
        setSvgPartTransform(lunaRig.parts['whiskers'], 0, 0, Math.sin(sec * 2.6) * 2.2, 1 + Math.sin(sec * 3.1) * 0.025, 1);

        var meowOpen = 0;
        var meowBubbleAlpha = 0;
        var zzzBubbleAlpha = 0;
        var catHeadY = -catBreathe * 1.8;
        var catHeadRot = Math.sin(sec * 1.1) * 1.5;
        lunaRig.extraEyelidClosure = 0;

        if (isMeowing) {
          var mElapsed = nowTs - lunaRig.actionStart;
          // Smooth opening and closing mouth during "Meow~"
          var openEnd = lunaRig.actionDuration - 320;
          if (mElapsed >= 80 && mElapsed <= openEnd) {
            meowOpen = Math.sin(((mElapsed - 80) / (openEnd - 80)) * Math.PI);
          }
          catHeadY -= meowOpen * 4.5;
          catHeadRot += meowOpen * 3.2;

          var mIn = Math.min(1, mElapsed / 200);
          var mOut = Math.min(1, (lunaRig.actionDuration - mElapsed) / 260);
          meowBubbleAlpha = Math.max(0, Math.min(mIn, mOut));
        } else if (isPurring) {
          var zElapsed = nowTs - lunaRig.actionStart;
          var zIn = Math.min(1, zElapsed / 320);
          var zOut = Math.min(1, (lunaRig.actionDuration - zElapsed) / 360);
          zzzBubbleAlpha = Math.max(0, Math.min(zIn, zOut));
          // Contented resting/purring eyes close softly while "Purr… zzz" floats
          lunaRig.extraEyelidClosure = zzzBubbleAlpha * 0.85;
          catHeadY += zzzBubbleAlpha * 2.2;
          catHeadRot -= zzzBubbleAlpha * 2.0;
        }

        setSvgPartTransform(lunaRig.parts['head'], 0, catHeadY, catHeadRot, 1, 1);

        if (lunaRig.parts['mouth-closed']) {
          lunaRig.parts['mouth-closed'].setAttribute('opacity', meowOpen > 0.15 ? '0' : '1');
        }
        if (lunaRig.parts['mouth-open']) {
          lunaRig.parts['mouth-open'].setAttribute('opacity', meowOpen > 0.15 ? '1' : '0');
          setSvgPartTransform(lunaRig.parts['mouth-open'], 0, meowOpen * 1.2, 0, 0.85 + meowOpen * 0.25, Math.max(0.15, meowOpen * 1.2));
        }

        setDialogueState(
          lunaRig.parts['dialogue-meow'],
          meowBubbleAlpha,
          0,
          (1 - meowBubbleAlpha) * 7 - meowOpen * 2.5,
          0.92 + meowBubbleAlpha * 0.08
        );
        setDialogueState(
          lunaRig.parts['dialogue-zzz'],
          zzzBubbleAlpha,
          Math.sin(sec * 2.5) * 2,
          (1 - zzzBubbleAlpha) * 8 - (isPurring ? ((nowTs - lunaRig.actionStart) / lunaRig.actionDuration) * 6 : 0),
          0.92 + zzzBubbleAlpha * 0.08
        );

        updateAnimalBlink(lunaRig, nowTs);
      }

      // Helper: Mobile Clover (Meadow Bunny — exact scenic_rails.php artwork) happily nibbling a carrot beside the search bar
      function animateCloverGnawRig(cloverRig, nowTs, sec) {
        if (cloverRig.actionType === 'gnawing' && nowTs - cloverRig.actionStart >= cloverRig.actionDuration) {
          cloverRig.actionType = 'pause';
          cloverRig.actionStart = nowTs;
          cloverRig.actionDuration = 1050;
        } else if (cloverRig.actionType !== 'gnawing' && nowTs - cloverRig.actionStart >= cloverRig.actionDuration) {
          cloverRig.actionType = 'gnawing';
          cloverRig.actionStart = nowTs;
          cloverRig.actionDuration = 2400;
        }

        var isNibbling = cloverRig.actionType === 'gnawing';
        var bunnyBreathe = Math.sin(sec * 2.9 + 1.7);
        var gElapsed = nowTs - cloverRig.actionStart;

        var burstBlend = 0;
        if (isNibbling) {
          var fadeIn = Math.min(1, gElapsed / 220);
          var fadeOut = Math.min(1, (cloverRig.actionDuration - gElapsed) / 220);
          burstBlend = Math.max(0, Math.min(fadeIn, fadeOut));
        }

        // Rhythmic happy carrot nibble (~3.4 nibbles/sec)
        var biteWave = isNibbling ? ((Math.sin(gElapsed * 0.0215) + 1) * 0.5) * burstBlend : 0;
        var jawOpen = isNibbling ? (1 - biteWave) * burstBlend : 0;

        // Gentle upright breathing torso (exact scenic_rails.php Clover motion)
        setSvgPartTransform(
          cloverRig.parts['chest'],
          0,
          -bunnyBreathe * 1.8,
          0,
          1 + bunnyBreathe * 0.036,
          1 + bunnyBreathe * 0.044
        );

        // Fluffy cottontail happy subtle wiggle
        if (cloverRig.parts['tail']) {
          setSvgPartTransform(
            cloverRig.parts['tail'],
            0,
            isNibbling ? Math.sin(sec * 13) * 1.4 * burstBlend : -bunnyBreathe * 1.0,
            isNibbling ? Math.sin(sec * 13) * 4.5 * burstBlend : 0,
            1,
            1
          );
        }

        // Upright head with a natural gentle downward nibble bob (stays 100% seated on torso)
        var headBobY = -bunnyBreathe * 1.5 + burstBlend * 2.0 + biteWave * 2.4;
        var headRot = isNibbling ? (Math.sin(gElapsed * 0.0105) * 2.4 * burstBlend) : (Math.sin(sec * 1.5) * 1.5);
        setSvgPartTransform(cloverRig.parts['head'], 0, headBobY, headRot, 1, 1);

        // Independent tall pink-lined ears bobbing naturally
        var earL = Math.sin(sec * 2.1) * 7.0 + Math.cos(sec * 3.4) * 3.0 - biteWave * 6.5;
        var earR = Math.cos(sec * 1.85 + 0.9) * 8.0 + Math.sin(sec * 2.9) * 3.0 + biteWave * 7.0;
        setSvgPartTransform(cloverRig.parts['ear-l'], 0, 0, earL, 1, 1);
        setSvgPartTransform(cloverRig.parts['ear-r'], 0, 0, earR, 1, 1);

        // Crisp toggle between resting smile and open nibbling mouth + white bunny buck tooth
        var showNibbleMouth = isNibbling && burstBlend > 0.22;
        if (cloverRig.parts['mouth-closed']) {
          cloverRig.parts['mouth-closed'].setAttribute('opacity', showNibbleMouth ? '0' : '1');
        }
        if (cloverRig.parts['mouth-gnaw']) {
          cloverRig.parts['mouth-gnaw'].setAttribute('opacity', showNibbleMouth ? '1' : '0');
        }
        if (cloverRig.parts['mouth-cavity']) {
          setSvgPartTransform(
            cloverRig.parts['mouth-cavity'],
            0,
            jawOpen * 1.4,
            0,
            0.90 + jawOpen * 0.16,
            0.46 + jawOpen * 0.66
          );
        }
        if (cloverRig.parts['tooth']) {
          setSvgPartTransform(
            cloverRig.parts['tooth'],
            0,
            biteWave * 1.8,
            0,
            1,
            0.94 + jawOpen * 0.16
          );
        }

        // Carrot held in front paws lifting slightly into each nibble
        if (cloverRig.parts['carrot']) {
          var carrotY = -bunnyBreathe * 1.4 - burstBlend * 4.0 + biteWave * 2.2;
          var carrotRot = burstBlend * -3.5 + biteWave * 4.5;
          setSvgPartTransform(cloverRig.parts['carrot'], 0, carrotY, carrotRot, 1, 1);
        }

        // Rapid bunny nose & whisker twitching
        var noseTwitch = Math.sin(sec * 13.5) * (isNibbling ? 0.95 : Math.max(0, Math.sin(sec * 2.2)));
        setSvgPartTransform(
          cloverRig.parts['nose'],
          0,
          noseTwitch * -1.6 - jawOpen * 0.9,
          noseTwitch * 1.6,
          1 + Math.abs(noseTwitch) * 0.06,
          1 - Math.abs(noseTwitch) * 0.04
        );

        updateAnimalBlink(cloverRig, nowTs);
      }

      // 4. CAT: LUNA (Silver Tabby — Meowing & Purring with Temporary "Meow~" & "Purr… zzz" Indicators)
      var luna = rigs['luna'];
      if (luna) {
        animateLunaRig(luna, now, t);
      }

      // Mobile Homepage Companions (390 x 844 / <= 480px: Luna at Reviews + Clover gnawing Search)
      if (mobileCompanionMq && mobileCompanionMq.matches) {
        if (mobileRigs['luna']) {
          animateLunaRig(mobileRigs['luna'], now, t);
        }
        if (mobileRigs['clover']) {
          animateCloverGnawRig(mobileRigs['clover'], now, t);
        }
      }

      // 5. BUNNY: CLOVER (Meadow Bunny — Independently Articulated Living Ears, Twitching Nose & Breathing)
      var clover = rigs['clover'];
      if (clover) {
        updateWoodlandFoliage(clover, t);

        if (clover.actionType === 'idle' && now >= clover.nextActionAt) {
          var r = Math.random();
          clover.actionType = r < 0.36 ? 'perk-left' : (r < 0.72 ? 'perk-right' : 'perk-both');
          clover.actionStart = now;
          clover.actionDuration = 950 + Math.random() * 650;
        } else if (clover.actionType !== 'idle' && now - clover.actionStart >= clover.actionDuration) {
          clover.actionType = 'idle';
          clover.nextActionAt = now + 1600 + Math.random() * 2200;
        }

        // Gentle breathing chest
        var bunnyBreathe = Math.sin(t * 2.9 + 1.7);
        setSvgPartTransform(clover.parts['chest'], 0, -bunnyBreathe * 2.0, 0, 1 + bunnyBreathe * 0.038, 1 + bunnyBreathe * 0.046);
        setSvgPartTransform(clover.parts['head'], 0, -bunnyBreathe * 1.6, Math.sin(t * 1.5) * 1.4, 1, 1);

        // Independent Left & Right Ear rotations + sudden ear perks/twitches
        var earLeftAngle = Math.sin(t * 2.1) * 7.5 + Math.cos(t * 3.4) * 3.5;
        var earRightAngle = Math.cos(t * 1.85 + 0.9) * 8.5 + Math.sin(t * 2.9) * 3.5;

        if (clover.actionType !== 'idle') {
          var cElapsed = now - clover.actionStart;
          var perkPulse = Math.sin((cElapsed / clover.actionDuration) * Math.PI) * (1 + 0.35 * Math.sin(cElapsed * 0.028));
          if (clover.actionType === 'perk-left' || clover.actionType === 'perk-both') {
            earLeftAngle -= perkPulse * 18;
          }
          if (clover.actionType === 'perk-right' || clover.actionType === 'perk-both') {
            earRightAngle += perkPulse * 20;
          }
        }

        setSvgPartTransform(clover.parts['ear-l'], 0, 0, earLeftAngle, 1, 1);
        setSvgPartTransform(clover.parts['ear-r'], 0, 0, earRightAngle, 1, 1);

        // Rapid bunny nose & whisker twitching
        var noseTwitch = Math.sin(t * 11.5) * Math.max(0, Math.sin(t * 2.2));
        setSvgPartTransform(
          clover.parts['nose'],
          0,
          noseTwitch * -2.2,
          noseTwitch * 1.8,
          1 + Math.abs(noseTwitch) * 0.08,
          1 - Math.abs(noseTwitch) * 0.05
        );

        updateAnimalBlink(clover, now);
      }

      // 6. BIRD: PIP (Woodland Songbird — Split Upper/Lower Beak Chirping, Wing Flutter & Temporary "Chirp! ♫")
      var pip = rigs['pip'];
      if (pip) {
        updateWoodlandFoliage(pip, t);

        if (pip.actionType === 'idle' && now >= pip.nextActionAt) {
          pip.actionType = 'chirping';
          pip.actionStart = now;
          pip.actionDuration = 1380;
        } else if (pip.actionType === 'chirping' && now - pip.actionStart >= pip.actionDuration) {
          pip.actionType = 'idle';
          pip.nextActionAt = now + 3100 + Math.random() * 2700;
        }

        var pipBreathe = Math.sin(t * 3.4 + 0.4);
        setSvgPartTransform(pip.parts['chest'], 0, 0, 0, 1 + pipBreathe * 0.035, 1 + pipBreathe * 0.04);

        var chirpOpen = 0;
        var chirpBubbleAlpha = 0;
        var bodyY = -pipBreathe * 1.4;
        var bodyRot = Math.sin(t * 1.8) * 1.6;
        var headRot = Math.sin(t * 2.3) * 2.8;
        var wingRot = Math.sin(t * 2.6) * 2.5;
        var wingSy = 1;

        if (pip.actionType === 'chirping') {
          var pElapsed = now - pip.actionStart;
          // Three crisp chirps ("Chirp-chirp-chirp!")
          var c1 = pElapsed >= 50 && pElapsed <= 330 ? Math.sin(((pElapsed - 50) / 280) * Math.PI) : 0;
          var c2 = pElapsed >= 410 && pElapsed <= 700 ? Math.sin(((pElapsed - 410) / 290) * Math.PI) : 0;
          var c3 = pElapsed >= 780 && pElapsed <= 1080 ? Math.sin(((pElapsed - 780) / 300) * Math.PI) : 0;
          chirpOpen = Math.max(c1, c2, c3);

          bodyY -= chirpOpen * 6.0;
          bodyRot -= chirpOpen * 4.5;
          headRot += chirpOpen * 5.5;
          wingRot = -chirpOpen * 18;
          wingSy = 1 + chirpOpen * 0.08;

          var cIn = Math.min(1, pElapsed / 170);
          var cOut = Math.min(1, (pip.actionDuration - pElapsed) / 230);
          chirpBubbleAlpha = Math.max(0, Math.min(cIn, cOut));
        }

        setSvgPartTransform(pip.parts['body'], 0, bodyY, bodyRot, 1, 1);
        setSvgPartTransform(pip.parts['head'], 0, 0, headRot, 1, 1);
        setSvgPartTransform(pip.parts['wing'], 0, 0, wingRot, 1, wingSy);
        setSvgPartTransform(pip.parts['tail'], 0, 0, Math.sin(t * 3.1) * 4 + chirpOpen * 6, 1, 1);

        // Visibly open and close upper and lower beak mandibles
        setSvgPartTransform(pip.parts['beak-top'], 0, 0, chirpOpen * 16, 1, 1);
        setSvgPartTransform(pip.parts['beak-bottom'], 0, 0, -chirpOpen * 20, 1, 1);
        if (pip.parts['beak-cavity']) {
          pip.parts['beak-cavity'].setAttribute('opacity', chirpOpen > 0.15 ? '1' : '0');
        }

        setDialogueState(
          pip.parts['dialogue-chirp'],
          chirpBubbleAlpha,
          0,
          (1 - chirpBubbleAlpha) * 7 - chirpOpen * 3,
          0.92 + chirpBubbleAlpha * 0.08 + chirpOpen * 0.04
        );

        updateAnimalBlink(pip, now);
      }

      window.requestAnimationFrame(tickPetWorld);
    }

    window.requestAnimationFrame(tickPetWorld);

    // Subtle GPU Depth Parallax on Scroll for the 2 Active Animals on the Page
    var rafPending = false;
    var updateScrollParallax = function () {
      rafPending = false;
      var scrollY = window.scrollY || window.pageYOffset || 0;
      var canopyOffset = Math.sin(scrollY * 0.008) * 3.5;
      var charOffset = Math.cos(scrollY * 0.006) * 2.5;
      var underOffset = Math.sin(scrollY * 0.007 + 1.2) * -3;

      sceneFigures.forEach(function (fig) {
        if (!fig.classList.contains('is-active')) return;
        var canopy = fig.querySelector('.scenic-canopy');
        var character = fig.querySelector('.scenic-character');
        var undergrowth = fig.querySelector('.scenic-undergrowth');
        if (canopy) {
          canopy.style.transform = 'translate3d(0, ' + canopyOffset.toFixed(2) + 'px, 0) scale(1)';
        }
        if (character) {
          character.style.transform = 'translate3d(0, ' + charOffset.toFixed(2) + 'px, 0) scale(1)';
        }
        if (undergrowth) {
          undergrowth.style.transform = 'translate3d(0, ' + underOffset.toFixed(2) + 'px, 0) scale(1)';
        }
      });
    };

    window.addEventListener(
      'scroll',
      function () {
        if (!rafPending) {
          rafPending = true;
          window.requestAnimationFrame(updateScrollParallax);
        }
      },
      { passive: true }
    );
  }

  // ---- Pet Store Business Manager Interactions ----

  // 1. Stock Adjustment Return Reason & Inspection Toggle
  document.querySelectorAll('.stock-adj-form').forEach(function (form) {
    var reasonSelect = form.querySelector('.inc-reason-select');
    var inspectionWrap = form.querySelector('.return-inspection-wrap');
    var inspectionCheck = form.querySelector('.inspection-checkbox');
    var submitBtn = form.querySelector('button[type="submit"]');
    if (!reasonSelect || !inspectionWrap) return;

    function syncInspection() {
      var val = reasonSelect.value;
      var isReturn = val.indexOf('Returned product') !== -1;
      if (isReturn) {
        inspectionWrap.style.display = 'block';
        if (inspectionCheck && !inspectionCheck.checked) {
          submitBtn.disabled = true;
        } else {
          submitBtn.disabled = false;
        }
      } else {
        inspectionWrap.style.display = 'none';
        submitBtn.disabled = false;
      }
    }

    reasonSelect.addEventListener('change', syncInspection);
    if (inspectionCheck) {
      inspectionCheck.addEventListener('change', syncInspection);
    }
  });

  // 2. Operating Hours Day Toggle & Custom Time Picker Sync
  function syncCustomTimePicker(picker) {
    var hrSel = picker.querySelector('.time-hour');
    var minSel = picker.querySelector('.time-minute');
    var ampmSel = picker.querySelector('.time-ampm');
    var hiddenInp = picker.querySelector('.time-hidden-val');
    if (!hrSel || !minSel || !ampmSel || !hiddenInp) return;

    var h = parseInt(hrSel.value, 10);
    var m = minSel.value;
    var ap = ampmSel.value;

    if (ap === 'PM' && h < 12) h += 12;
    if (ap === 'AM' && h === 12) h = 0;

    var formatted = (h < 10 ? '0' : '') + h + ':' + m + ':00';
    hiddenInp.value = formatted;
  }

  document.querySelectorAll('.custom-time-picker').forEach(function (picker) {
    picker.querySelectorAll('.time-select').forEach(function (sel) {
      sel.addEventListener('change', function () {
        syncCustomTimePicker(picker);
      });
    });
  });

  document.querySelectorAll('.day-open-toggle').forEach(function (chk) {
    chk.addEventListener('change', function () {
      var day = chk.getAttribute('data-day');
      var label = chk.closest('label').querySelector('.day-status-label');
      var pickers = document.querySelectorAll('.custom-time-picker[data-day="' + day + '"]');
      if (chk.checked) {
        if (label) label.textContent = 'Open';
        pickers.forEach(function (p) {
          p.classList.remove('is-disabled');
          p.querySelectorAll('select').forEach(function (s) { s.disabled = false; });
          var hidden = p.querySelector('.time-hidden-val');
          if (hidden) hidden.disabled = false;
        });
      } else {
        if (label) label.textContent = 'Closed';
        pickers.forEach(function (p) {
          p.classList.add('is-disabled');
          p.querySelectorAll('select').forEach(function (s) { s.disabled = true; });
          var hidden = p.querySelector('.time-hidden-val');
          if (hidden) hidden.disabled = true;
        });
      }
    });
  });

  // 3. Multi-Step Purchase Order Modal
  var poModal = document.getElementById('po-create-modal');
  if (poModal) {
    var poStep1 = document.getElementById('po-step-1');
    var poStep2 = document.getElementById('po-step-2');
    var step1Ind = document.getElementById('step-1-indicator');
    var step2Ind = document.getElementById('step-2-indicator');
    var addProdBtn = document.getElementById('po-add-product-btn');
    var itemsContainer = document.getElementById('po-items-container');
    var continueBtn = document.getElementById('po-step-1-continue-btn');
    var backBtn = document.getElementById('po-step-2-back-btn');
    var confirmBtn = document.getElementById('po-confirm-order-btn');
    var supplierNameInput = document.getElementById('po-supplier-name');
    var contactPersonInput = document.getElementById('po-contact-person');
    var supplierEmailInput = document.getElementById('po-supplier-email');
    var supplierPhoneInput = document.getElementById('po-supplier-phone');
    var optTpl = document.getElementById('po-product-options-template');

    var poItemIndex = 0;

    function checkStep1Validity() {
      var itemRows = itemsContainer.querySelectorAll('.po-item-row');
      var hasValidProduct = false;
      itemRows.forEach(function (row) {
        var sel = row.querySelector('select');
        var qty = row.querySelector('input[type="number"]');
        if (sel && sel.value !== '' && qty && parseInt(qty.value, 10) > 0) {
          hasValidProduct = true;
        }
      });
      if (continueBtn) {
        continueBtn.disabled = !hasValidProduct;
      }
    }

    function checkStep2Validity() {
      var nameVal = supplierNameInput ? supplierNameInput.value.trim() : '';
      var contactVal = contactPersonInput ? contactPersonInput.value.trim() : '';
      var emailVal = supplierEmailInput ? supplierEmailInput.value.trim() : '';
      var phoneVal = supplierPhoneInput ? supplierPhoneInput.value.trim() : '';

      var hasContactMethod = emailVal.length > 0 || phoneVal.length > 0;
      var isValid = nameVal.length > 0 && contactVal.length > 0 && hasContactMethod;
      if (confirmBtn) {
        confirmBtn.disabled = !isValid;
      }
    }

    if (addProdBtn && optTpl) {
      addProdBtn.addEventListener('click', function () {
        var row = document.createElement('div');
        row.className = 'po-item-row row';
        row.style.gap = '0.75rem';
        row.style.marginBottom = '0.75rem';
        row.style.alignItems = 'center';

        row.innerHTML =
          '<div style="flex: 2;">' +
          '<select name="items[' + poItemIndex + '][business_product_id]" required style="width: 100%;">' +
          optTpl.innerHTML +
          '</select>' +
          '</div>' +
          '<div style="width: 130px;">' +
          '<input type="number" name="items[' + poItemIndex + '][quantity_ordered]" min="1" value="10" required style="width: 100%;" placeholder="Quantity">' +
          '</div>' +
          '<button type="button" class="btn ghost btn-sm po-remove-row-btn" style="color: var(--danger, #dc2626);" title="Remove row">&times;</button>';

        itemsContainer.appendChild(row);
        poItemIndex++;

        row.querySelector('select').addEventListener('change', checkStep1Validity);
        row.querySelector('input[type="number"]').addEventListener('input', checkStep1Validity);
        row.querySelector('.po-remove-row-btn').addEventListener('click', function () {
          row.remove();
          checkStep1Validity();
        });

        checkStep1Validity();
      });
    }

    if (continueBtn) {
      continueBtn.addEventListener('click', function () {
        poStep1.style.display = 'none';
        poStep2.style.display = 'block';
        if (step1Ind) step1Ind.style.color = 'var(--muted, #9ca3af)';
        if (step2Ind) step2Ind.style.color = 'var(--primary, #0284c7)';
        checkStep2Validity();
      });
    }

    if (backBtn) {
      backBtn.addEventListener('click', function () {
        poStep2.style.display = 'none';
        poStep1.style.display = 'block';
        if (step1Ind) step1Ind.style.color = 'var(--primary, #0284c7)';
        if (step2Ind) step2Ind.style.color = 'var(--muted, #9ca3af)';
      });
    }

    [supplierNameInput, contactPersonInput, supplierEmailInput, supplierPhoneInput].forEach(function (inp) {
      if (inp) {
        inp.addEventListener('input', checkStep2Validity);
      }
    });
  }

  // 4. Payment Settings E-Wallet OTP Workflow (GCash & Maya)
  function initEWalletOtp(service) {
    var mobileInput = document.getElementById(service + '-mobile');
    var sendBtn = document.getElementById(service + '-send-otp-btn');
    var otpInput = document.getElementById(service + '-otp');
    var verifyBtn = document.getElementById(service + '-verify-otp-btn');
    var confirmBtn = document.getElementById(service + '-confirm-btn');
    var isVerifiedInput = document.getElementById(service + '-is-verified');
    var noticeEl = document.getElementById(service + '-otp-notice');
    var statusEl = document.getElementById(service + '-verify-status');
    var badgeEl = document.getElementById(service + '-badge');

    if (!mobileInput || !sendBtn) return;

    var csrfToken = '';
    var csrfInput = document.querySelector('input[name="csrf_token"]') || document.querySelector('input[name="_csrf"]');
    if (csrfInput) csrfToken = csrfInput.value;

    function checkPhone() {
      var val = mobileInput.value.replace(/[^0-9]/g, '');
      sendBtn.disabled = !(val.length >= 10 && val.length <= 12);
    }
    mobileInput.addEventListener('input', checkPhone);
    checkPhone();

    sendBtn.addEventListener('click', function () {
      sendBtn.disabled = true;
      sendBtn.textContent = 'Sending...';
      if (noticeEl) noticeEl.textContent = 'Contacting SMS gateway verification service...';

      var body = new URLSearchParams();
      body.append('service_type', service);
      body.append('mobile_number', mobileInput.value.trim());
      body.append('csrf_token', csrfToken);

      fetch('/manager/settings/send-otp', {
        method: 'POST',
        headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
        body: body.toString()
      })
        .then(function (r) { return r.json(); })
        .then(function (data) {
          sendBtn.textContent = 'Send OTP';
          sendBtn.disabled = false;
          if (data.ok) {
            if (noticeEl) {
              noticeEl.style.color = 'var(--success, #16a34a)';
              noticeEl.textContent = data.message;
            }
            if (otpInput) {
              otpInput.disabled = false;
              otpInput.focus();
            }
          } else {
            if (noticeEl) {
              noticeEl.style.color = 'var(--danger, #dc2626)';
              noticeEl.textContent = data.message || 'Failed to dispatch verification code.';
            }
          }
        })
        .catch(function () {
          sendBtn.textContent = 'Send OTP';
          sendBtn.disabled = false;
          if (noticeEl) {
            noticeEl.style.color = 'var(--danger, #dc2626)';
            noticeEl.textContent = 'Network error while contacting verification service.';
          }
        });
    });

    if (otpInput && verifyBtn) {
      otpInput.addEventListener('input', function () {
        var v = otpInput.value.trim();
        verifyBtn.disabled = !(v.length === 6 && /^\d+$/.test(v));
      });

      verifyBtn.addEventListener('click', function () {
        verifyBtn.disabled = true;
        verifyBtn.textContent = 'Verifying...';

        var body = new URLSearchParams();
        body.append('service_type', service);
        body.append('mobile_number', mobileInput.value.trim());
        body.append('otp', otpInput.value.trim());
        body.append('csrf_token', csrfToken);

        fetch('/manager/settings/verify-otp', {
          method: 'POST',
          headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
          body: body.toString()
        })
          .then(function (r) { return r.json(); })
          .then(function (data) {
            verifyBtn.textContent = 'Verify OTP';
            if (data.ok) {
              if (statusEl) {
                statusEl.style.color = 'var(--success, #16a34a)';
                statusEl.textContent = 'Verified: ' + data.message;
              }
              if (badgeEl) {
                badgeEl.className = 'status ok';
                badgeEl.textContent = 'Verified';
              }
              if (isVerifiedInput) isVerifiedInput.value = '1';
              if (confirmBtn) confirmBtn.disabled = false;
            } else {
              verifyBtn.disabled = false;
              if (statusEl) {
                statusEl.style.color = 'var(--danger, #dc2626)';
                statusEl.textContent = data.message || 'OTP verification failed.';
              }
            }
          })
          .catch(function () {
            verifyBtn.textContent = 'Verify OTP';
            verifyBtn.disabled = false;
            if (statusEl) {
              statusEl.style.color = 'var(--danger, #dc2626)';
              statusEl.textContent = 'Verification server error.';
            }
          });
      });
    }
  }

  initEWalletOtp('gcash');
  initEWalletOtp('maya');

  // ==========================================
  // Grooming & Veterinary Weekly Calendar & Speech-Bubble Dialogue
  // ==========================================
  function closeAllCalendarSpeechBubbles(scopeEl) {
    var wrap = scopeEl || document.getElementById('grooming-cal-body-wrap');
    if (!wrap) return;
    wrap.querySelectorAll('.grooming-speech-bubble').forEach(function (b) {
      b.classList.remove('is-open');
      b.setAttribute('hidden', 'hidden');
    });
    wrap.querySelectorAll('.grooming-cal-appt-block').forEach(function (blk) {
      blk.classList.remove('is-selected');
      blk.setAttribute('aria-expanded', 'false');
    });
  }

  function bindManagerCalendarIn(root) {
    var scope = root || document;
    var monthPicker = scope.querySelector ? scope.querySelector('#grooming-cal-month-picker') : document.getElementById('grooming-cal-month-picker');
    if (monthPicker && !monthPicker._calPickerBound) {
      monthPicker._calPickerBound = true;
      monthPicker.addEventListener('change', function () {
        var val = (monthPicker.value || '').trim();
        if (/^\d{4}-\d{2}$/.test(val)) {
          var url = new URL(window.location.href);
          url.searchParams.set('start', val + '-01');
          url.searchParams.delete('month');
          url.searchParams.delete('select');
          var regionEl = monthPicker.closest('[data-async-region]');
          var regionId = regionEl ? (regionEl.getAttribute('data-async-region') || '') : '';
          if (regionId && window.PawCarinoUI && window.PawCarinoUI.async && typeof window.PawCarinoUI.async.loadRegion === 'function') {
            window.PawCarinoUI.async.loadRegion(regionId, url.toString(), 'push');
          } else {
            window.location.href = url.toString();
          }
        }
      });
    }

    var calBodyWrap = scope.querySelector ? scope.querySelector('#grooming-cal-body-wrap') : document.getElementById('grooming-cal-body-wrap');
    if (calBodyWrap && !calBodyWrap._calBodyBound) {
      calBodyWrap._calBodyBound = true;

      function openSpeechBubbleForBlock(block) {
        if (!block) return;
        var apptId = block.getAttribute('data-appt-id');
        var bubble = document.getElementById('grooming-speech-bubble-' + apptId);
        if (!bubble) return;

        closeAllCalendarSpeechBubbles(calBodyWrap);

        block.classList.add('is-selected');
        block.setAttribute('aria-expanded', 'true');
        bubble.removeAttribute('hidden');
        bubble.classList.add('is-open');

        var wrapRect = calBodyWrap.getBoundingClientRect();
        var blockRect = block.getBoundingClientRect();
        var dayIdx = parseInt(block.getAttribute('data-day-index') || '0', 10);

        var relTop = blockRect.top - wrapRect.top;
        var relLeft = blockRect.left - wrapRect.left;
        var relRight = blockRect.right - wrapRect.left;

        var bubbleWidth = bubble.offsetWidth || 360;
        var bubbleTop = Math.max(8, relTop - 10);
        var tailOffsetTop = Math.max(16, Math.min(48, (blockRect.top - wrapRect.top) - bubbleTop + 12));

        var tailEl = bubble.querySelector('.grooming-speech-bubble-tail');
        if (tailEl) {
          tailEl.style.top = tailOffsetTop + 'px';
        }

        if (dayIdx >= 4 && (relLeft - bubbleWidth - 14) >= 8) {
          bubble.classList.remove('tail-left');
          bubble.classList.add('tail-right');
          bubble.style.left = Math.max(8, relLeft - bubbleWidth - 12) + 'px';
        } else {
          bubble.classList.remove('tail-right');
          bubble.classList.add('tail-left');
          var targetLeft = relRight + 12;
          if (targetLeft + bubbleWidth > wrapRect.width - 8) {
            targetLeft = Math.max(8, wrapRect.width - bubbleWidth - 8);
          }
          bubble.style.left = targetLeft + 'px';
        }
        bubble.style.top = bubbleTop + 'px';
      }

      calBodyWrap.addEventListener('click', function (ev) {
        var closeBtn = ev.target.closest('[data-close-bubble]');
        if (closeBtn) {
          ev.preventDefault();
          closeAllCalendarSpeechBubbles(calBodyWrap);
          return;
        }

        var apptBlock = ev.target.closest('.grooming-cal-appt-block');
        if (apptBlock) {
          ev.preventDefault();
          if (apptBlock.classList.contains('is-selected')) {
            closeAllCalendarSpeechBubbles(calBodyWrap);
          } else {
            openSpeechBubbleForBlock(apptBlock);
          }
          return;
        }

        if (!ev.target.closest('.grooming-speech-bubble')) {
          closeAllCalendarSpeechBubbles(calBodyWrap);
        }
      });

      var initialSelectedBlock = calBodyWrap.querySelector('.grooming-cal-appt-block.is-selected');
      if (initialSelectedBlock) {
        openSpeechBubbleForBlock(initialSelectedBlock);
      }
    }
  }

  bindManagerCalendarIn(document);
  document.addEventListener('keydown', function (ev) {
    if (ev.key === 'Escape') {
      closeAllCalendarSpeechBubbles();
    }
  });

  // ==========================================
  // Temporary Inventory Access Key (Generate / View / Live Expiry)
  // ==========================================
  var genInvKeyForm = document.getElementById('generate-inv-key-form');
  if (genInvKeyForm) {
    genInvKeyForm.addEventListener('submit', function (ev) {
      if (genInvKeyForm._submitting) {
        ev.preventDefault();
        return;
      }
      genInvKeyForm._submitting = true;
      var btn = document.getElementById('generate-inv-key-btn');
      if (btn) {
        btn.disabled = true;
      }
    });
  }

  var copyKeyBtn = document.getElementById('copy-inv-key-btn');
  if (copyKeyBtn) {
    copyKeyBtn.addEventListener('click', function () {
      var keyText = copyKeyBtn.getAttribute('data-copy-key') || '';
      if (!keyText) return;
      if (navigator.clipboard && typeof navigator.clipboard.writeText === 'function') {
        navigator.clipboard.writeText(keyText).then(function () {
          copyKeyBtn.textContent = 'Copied!';
          setTimeout(function () {
            copyKeyBtn.textContent = 'Copy Key';
          }, 1600);
        }).catch(function () { });
      }
    });
  }

  var viewInvKeyBtn = document.getElementById('view-inv-key-btn');
  var invKeyCountdown = document.getElementById('inv-key-countdown');
  if (viewInvKeyBtn) {
    var initSecs = parseInt(
      (invKeyCountdown && invKeyCountdown.getAttribute('data-seconds-remaining')) ||
      viewInvKeyBtn.getAttribute('data-key-seconds') ||
      '0',
      10
    );
    if (!isNaN(initSecs) && initSecs > 0) {
      var startedAtMs = Date.now();
      var expiryTimer = setInterval(function () {
        var elapsed = Math.floor((Date.now() - startedAtMs) / 1000);
        var rem = initSecs - elapsed;
        if (rem <= 0) {
          clearInterval(expiryTimer);
          window.location.reload();
          return;
        }
        if (invKeyCountdown) {
          var mins = Math.floor(rem / 60);
          var secs = rem % 60;
          invKeyCountdown.textContent = mins > 0 ? (mins + 'm ' + secs + 's') : (secs + 's');
        }
      }, 1000);
    }
  }

  // ---- Administrator Profile Dropdown & Dark Mode Toggle ----
  function initAdminProfileDropdown() {
    var toggleBtn = document.getElementById('admin-profile-toggle');
    var dropdown = document.getElementById('admin-profile-dropdown');
    var darkModeBtn = document.getElementById('admin-dark-mode-toggle');
    var switchBtn = document.getElementById('profile-switch-btn');
    var switchMenu = document.getElementById('profile-switcher-menu');

    function closeSwitcherMenu() {
      if (switchMenu && switchBtn) {
        switchMenu.setAttribute('hidden', '');
        switchBtn.setAttribute('aria-expanded', 'false');
      }
      var parentBtns = document.querySelectorAll('.profile-switcher-parent-btn');
      parentBtns.forEach(function (btn) {
        btn.setAttribute('aria-expanded', 'false');
        var tid = btn.getAttribute('data-target');
        var u = document.getElementById('switcher-units-' + tid);
        if (u) u.setAttribute('hidden', '');
      });
    }

    if (toggleBtn && dropdown) {
      toggleBtn.addEventListener('click', function (e) {
        e.stopPropagation();
        var isOpen = !dropdown.hasAttribute('hidden');
        if (isOpen) {
          dropdown.setAttribute('hidden', '');
          toggleBtn.setAttribute('aria-expanded', 'false');
          closeSwitcherMenu();
        } else {
          dropdown.removeAttribute('hidden');
          toggleBtn.setAttribute('aria-expanded', 'true');
        }
      });

      document.addEventListener('click', function (e) {
        if (!dropdown.contains(e.target) && !toggleBtn.contains(e.target)) {
          dropdown.setAttribute('hidden', '');
          toggleBtn.setAttribute('aria-expanded', 'false');
          closeSwitcherMenu();
        }
      });

      document.addEventListener('keydown', function (e) {
        if (e.key === 'Escape' && !dropdown.hasAttribute('hidden')) {
          dropdown.setAttribute('hidden', '');
          toggleBtn.setAttribute('aria-expanded', 'false');
          closeSwitcherMenu();
          toggleBtn.focus();
        }
      });
    }

    if (switchBtn && switchMenu) {
      switchBtn.addEventListener('click', function (e) {
        e.preventDefault();
        e.stopPropagation();
        var isMenuOpen = !switchMenu.hasAttribute('hidden');
        if (isMenuOpen) {
          switchMenu.setAttribute('hidden', '');
          switchBtn.setAttribute('aria-expanded', 'false');
        } else {
          switchMenu.removeAttribute('hidden');
          switchBtn.setAttribute('aria-expanded', 'true');
        }
      });
    }

    var parentBtns = document.querySelectorAll('.profile-switcher-parent-btn');
    parentBtns.forEach(function (pBtn) {
      pBtn.addEventListener('click', function (e) {
        e.preventDefault();
        e.stopPropagation();
        var targetId = pBtn.getAttribute('data-target');
        var unitsMenu = document.getElementById('switcher-units-' + targetId);
        if (!unitsMenu) return;

        var isExpanded = pBtn.getAttribute('aria-expanded') === 'true';
        if (isExpanded) {
          unitsMenu.setAttribute('hidden', '');
          pBtn.setAttribute('aria-expanded', 'false');
        } else {
          parentBtns.forEach(function (otherBtn) {
            if (otherBtn !== pBtn) {
              otherBtn.setAttribute('aria-expanded', 'false');
              var otherTarget = otherBtn.getAttribute('data-target');
              var otherUnits = document.getElementById('switcher-units-' + otherTarget);
              if (otherUnits) otherUnits.setAttribute('hidden', '');
            }
          });
          unitsMenu.removeAttribute('hidden');
          pBtn.setAttribute('aria-expanded', 'true');
        }
      });
    });

    if (darkModeBtn) {
      var darkModeLabelEl = darkModeBtn.querySelector('[data-dark-mode-label]');
      var moonIconEl = darkModeBtn.querySelector('[data-dark-mode-icon="moon"]');
      var sunIconEl = darkModeBtn.querySelector('[data-dark-mode-icon="sun"]');
      var syncDarkModeBtn = function () {
        var isDark = document.documentElement.getAttribute('data-theme') === 'dark';
        var label = isDark ? 'Light Mode' : 'Dark Mode';
        if (darkModeLabelEl) {
          darkModeLabelEl.textContent = label;
        } else {
          darkModeBtn.textContent = label;
        }
        if (moonIconEl && sunIconEl) {
          if (isDark) {
            moonIconEl.setAttribute('hidden', '');
            sunIconEl.removeAttribute('hidden');
          } else {
            moonIconEl.removeAttribute('hidden');
            sunIconEl.setAttribute('hidden', '');
          }
        }
        darkModeBtn.setAttribute('aria-pressed', isDark ? 'true' : 'false');
      };
      var applyThemeState = function (toDark) {
        if (toDark) {
          document.documentElement.setAttribute('data-theme', 'dark');
          try { localStorage.setItem('vetgrpet_theme', 'dark'); } catch (err) { }
        } else {
          document.documentElement.removeAttribute('data-theme');
          try { localStorage.setItem('vetgrpet_theme', 'light'); } catch (err) { }
        }
        syncDarkModeBtn();
      };

      syncDarkModeBtn();
      darkModeBtn.addEventListener('click', function (e) {
        e.preventDefault();
        var isDark = document.documentElement.getAttribute('data-theme') === 'dark';
        var toDark = !isDark;
        var prefersReducedMotion = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;

        if (prefersReducedMotion || typeof document.startViewTransition !== 'function') {
          applyThemeState(toDark);
          return;
        }

        var avatarEl = toggleBtn || document.getElementById('admin-profile-toggle') || document.querySelector('.profile-avatar-btn');
        var rect = avatarEl ? avatarEl.getBoundingClientRect() : null;
        var cx = rect && rect.width > 0 ? (rect.left + rect.width / 2) : (window.innerWidth - 36);
        var cy = rect && rect.height > 0 ? (rect.top + rect.height / 2) : 32;
        var maxRadius = Math.hypot(
          Math.max(cx, window.innerWidth - cx),
          Math.max(cy, window.innerHeight - cy)
        ) + 2;

        var root = document.documentElement;
        var transitionClass = toDark ? 'theme-transition-to-dark' : 'theme-transition-to-light';
        root.classList.remove('theme-transition-to-dark', 'theme-transition-to-light');
        root.classList.add(transitionClass);

        var transition;
        try {
          transition = document.startViewTransition(function () {
            applyThemeState(toDark);
          });
        } catch (err) {
          root.classList.remove('theme-transition-to-dark', 'theme-transition-to-light');
          applyThemeState(toDark);
          return;
        }

        transition.ready.then(function () {
          var startClip = toDark
            ? ('circle(' + maxRadius + 'px at ' + cx + 'px ' + cy + 'px)')
            : ('circle(0px at ' + cx + 'px ' + cy + 'px)');
          var endClip = toDark
            ? ('circle(0px at ' + cx + 'px ' + cy + 'px)')
            : ('circle(' + maxRadius + 'px at ' + cx + 'px ' + cy + 'px)');

          root.animate(
            { clipPath: [startClip, endClip] },
            {
              duration: 580,
              easing: toDark ? 'cubic-bezier(0.4, 0, 0.2, 1)' : 'cubic-bezier(0.22, 1, 0.36, 1)',
              fill: 'both',
              pseudoElement: toDark ? '::view-transition-old(root)' : '::view-transition-new(root)'
            }
          );
        }).catch(function () {});

        transition.finished.finally(function () {
          root.classList.remove('theme-transition-to-dark', 'theme-transition-to-light');
        });
      });
    }
  }

  initAdminProfileDropdown();

  // =========================================================================
  // Guest & Customer Products & Dedicated Business Unit Catalog Pages
  // =========================================================================
  var productsRoot = document.querySelector('[data-products-root]');
  if (productsRoot) {
    var isCustomerSignedIn = productsRoot.getAttribute('data-signed-in') === '1';
    var catalogUnitId = parseInt(productsRoot.getAttribute('data-unit-catalog-page') || '0', 10) || 0;
    var catalogUnitName = productsRoot.getAttribute('data-unit-name') || '';
    var isDedicatedUnitCatalog = catalogUnitId > 0;
    var signinModal = document.getElementById('guest-checkout-signin-modal');
    var signinTitleEl = signinModal ? signinModal.querySelector('[data-signin-modal-title]') : null;
    var signinMessageEl = signinModal ? signinModal.querySelector('[data-signin-modal-message]') : null;
    var signinProceedLink = signinModal ? signinModal.querySelector('[data-signin-proceed-link]') : null;

    function openDialogModal(dlg, triggerEl) {
      if (!dlg || typeof dlg.showModal !== 'function') return;
      if (dlg.open) return;
      dlg._triggerBtn = triggerEl || null;
      document.body.classList.add('has-modal-open');
      dlg.showModal();
      var closeBtn = dlg.querySelector('[data-modal-close]');
      if (closeBtn && typeof closeBtn.focus === 'function') {
        setTimeout(function () { closeBtn.focus(); }, 40);
      }
    }

    function getCurrentCsrfToken() {
      var inp = productsRoot.querySelector('input[name="csrf_token"]')
        || document.querySelector('input[name="csrf_token"]');
      return inp ? (inp.value || '') : '';
    }

    function openGuestSigninPrompt(options) {
      if (!signinModal) return;
      if (signinTitleEl) {
        signinTitleEl.textContent = options.title || 'Sign in required';
      }
      if (signinMessageEl) {
        signinMessageEl.textContent = '';
        if (options.mode === 'add') {
          signinMessageEl.appendChild(document.createTextNode('Please sign in first to add '));
          var strongProd = document.createElement('strong');
          strongProd.textContent = options.productName || 'this item';
          signinMessageEl.appendChild(strongProd);
          signinMessageEl.appendChild(document.createTextNode(' to your '));
          var strongUnitAdd = document.createElement('strong');
          strongUnitAdd.textContent = options.unitName || 'business unit';
          signinMessageEl.appendChild(strongUnitAdd);
          signinMessageEl.appendChild(document.createTextNode(' cart.'));
        } else {
          signinMessageEl.appendChild(document.createTextNode('Please sign in to proceed to checkout for '));
          var strongUnit = document.createElement('strong');
          strongUnit.textContent = options.unitName || 'this business unit';
          signinMessageEl.appendChild(strongUnit);
          signinMessageEl.appendChild(document.createTextNode(' (' + (options.countText || '0 items') + '). Your cart items will be preserved when you sign in.'));
        }
      }
      if (signinProceedLink) {
        signinProceedLink.setAttribute('href', options.signinHref || '/login');
      }
      openDialogModal(signinModal, options.triggerEl || null);
    }

    function syncGlobalNavCart(generalTotal) {
      if (typeof generalTotal !== 'number' || isNaN(generalTotal)) return;
      var safeTotal = Math.max(0, Math.floor(generalTotal));
      var badgeEl = document.querySelector('[data-nav-cart-badge]');
      if (badgeEl) {
        badgeEl.textContent = String(safeTotal);
        if (safeTotal > 0) badgeEl.removeAttribute('hidden');
        else badgeEl.setAttribute('hidden', '');
      }
      var triggerEl = document.querySelector('[data-nav-cart-trigger]');
      if (triggerEl) {
        triggerEl.setAttribute('aria-label', 'Cart (' + safeTotal + ' item' + (safeTotal === 1 ? '' : 's') + ')');
      }
    }

    var productsToastEl = productsRoot.querySelector('[data-products-toast]');
    var productsToastTimer = null;

    function showPageCartToast(message, isError, linkHref, linkLabel) {
      if (window.PawCarinoUI && typeof window.PawCarinoUI.toast === 'function') {
        window.PawCarinoUI.toast(message, {
          type: isError ? 'error' : 'success',
          actionHref: (!isError && linkHref) ? linkHref : null,
          actionLabel: (!isError && linkLabel) ? linkLabel : null,
          duration: 5000
        });
        return;
      }
      if (!productsToastEl) return;
      if (productsToastTimer !== null) {
        clearTimeout(productsToastTimer);
        productsToastTimer = null;
      }
      productsToastEl.textContent = '';
      var msgSpan = document.createElement('span');
      msgSpan.className = 'cart-toast-msg';
      msgSpan.textContent = message;
      productsToastEl.appendChild(msgSpan);

      if (!isError && linkHref && linkLabel) {
        var actions = document.createElement('span');
        actions.className = 'cart-toast-actions';
        var cartLink = document.createElement('a');
        cartLink.className = 'cart-toast-link';
        cartLink.href = linkHref;
        cartLink.textContent = linkLabel;
        actions.appendChild(cartLink);
        productsToastEl.appendChild(actions);
      }

      var closeBtn = document.createElement('button');
      closeBtn.type = 'button';
      closeBtn.className = 'ui-toast-dismiss';
      closeBtn.setAttribute('aria-label', 'Dismiss notification');
      closeBtn.textContent = '\u00D7';
      closeBtn.addEventListener('click', function () {
        productsToastEl.classList.remove('is-visible');
        productsToastEl.setAttribute('hidden', 'hidden');
      });
      productsToastEl.appendChild(closeBtn);

      productsToastEl.classList.toggle('is-error', !!isError);
      productsToastEl.removeAttribute('hidden');
      productsToastEl.classList.add('is-visible');

      productsToastTimer = setTimeout(function () {
        productsToastEl.classList.remove('is-visible');
        setTimeout(function () {
          if (!productsToastEl.classList.contains('is-visible')) {
            productsToastEl.setAttribute('hidden', 'hidden');
          }
        }, 200);
      }, 4500);
    }

    var unitCartState = {
      items: [],
      count: parseInt(productsRoot.getAttribute('data-unit-count') || '0', 10) || 0,
      total: 0,
      total_formatted: '₱0.00'
    };

    if (isDedicatedUnitCatalog) {
      var initDataEl = document.getElementById('unit-cart-initial-data');
      if (initDataEl) {
        try {
          var parsedInit = JSON.parse(initDataEl.textContent || '{}');
          if (Array.isArray(parsedInit.items)) unitCartState.items = parsedInit.items;
          if (typeof parsedInit.count === 'number') unitCartState.count = Math.max(0, parsedInit.count);
          if (typeof parsedInit.total === 'number') unitCartState.total = parsedInit.total;
          if (typeof parsedInit.total_formatted === 'string') unitCartState.total_formatted = parsedInit.total_formatted;
        } catch (e) {}
      }
    }

    function formatPeso(amount) {
      var n = Number(amount);
      if (!isFinite(n)) n = 0;
      return '₱' + n.toFixed(2).replace(/\B(?=(\d{3})+(?!\d))/g, ',');
    }

    var dockEl = isDedicatedUnitCatalog ? productsRoot.querySelector('.unit-checkout-dock') : null;
    var dockBtnEl = dockEl ? dockEl.querySelector('[data-open-checkout-modal]') : null;
    var dockCountEl = dockEl ? dockEl.querySelector('[data-dock-count]') : null;
    var dockTotalEl = dockEl ? dockEl.querySelector('[data-dock-total]') : null;
    if (dockEl && dockEl.parentNode !== document.body) {
      document.body.appendChild(dockEl);
    }

    function syncCheckoutDock() {
      if (!isDedicatedUnitCatalog) return;
      var cnt = Math.max(0, unitCartState.count || 0);

      if (dockEl) {
        if (cnt > 0) dockEl.removeAttribute('hidden');
        else dockEl.setAttribute('hidden', '');
      }
      if (dockBtnEl) {
        dockBtnEl.disabled = cnt <= 0;
        if (cnt > 0) dockBtnEl.removeAttribute('disabled');
        else dockBtnEl.setAttribute('disabled', 'disabled');
      }
      if (dockCountEl) {
        dockCountEl.textContent = cnt > 0
          ? (cnt + ' item' + (cnt === 1 ? '' : 's') + ' in cart')
          : 'No items in cart';
      }
      if (dockTotalEl) {
        dockTotalEl.textContent = unitCartState.total_formatted || formatPeso(unitCartState.total);
        if (cnt > 0) dockTotalEl.removeAttribute('hidden');
        else dockTotalEl.setAttribute('hidden', '');
      }
    }

    var renderCheckoutModalIfOpen = function () {};

    function updateUnitCheckoutControls(unitId, count, generalTotal, payload) {
      var safeCount = Math.max(0, parseInt(count, 10) || 0);
      if (isDedicatedUnitCatalog && unitId === catalogUnitId) {
        productsRoot.setAttribute('data-unit-count', String(safeCount));
        unitCartState.count = safeCount;
        if (payload) {
          if (Array.isArray(payload.cart_items)) unitCartState.items = payload.cart_items;
          if (typeof payload.cart_total === 'number') unitCartState.total = payload.cart_total;
          if (typeof payload.cart_total_formatted === 'string') unitCartState.total_formatted = payload.cart_total_formatted;
        }
        syncCheckoutDock();
        renderCheckoutModalIfOpen();
      }

      if (typeof generalTotal === 'number') {
        syncGlobalNavCart(generalTotal);
      }
    }

    function showUnitFeedback(unitId, message, isError, generalCount) {
      var showCartLink = !isError && !isDedicatedUnitCatalog;
      var label = (typeof generalCount === 'number' && generalCount > 0)
        ? ('View cart (' + generalCount + ')')
        : 'View cart';
      showPageCartToast(message, isError, showCartLink ? '/cart' : null, showCartLink ? label : null);
    }

    // Dedicated Business Unit Catalog Page: Fixed Checkout Dock, Two-Step Checkout Modal & Leave Prompt
    if (isDedicatedUnitCatalog) {
      function runUnitCartPost(endpoint, extraParams, onDone) {
        var body = new URLSearchParams();
        body.set('csrf_token', getCurrentCsrfToken());
        if (extraParams) {
          Object.keys(extraParams).forEach(function (k) {
            body.set(k, extraParams[k]);
          });
        }
        fetch(endpoint, {
          method: 'POST',
          headers: {
            'Content-Type': 'application/x-www-form-urlencoded',
            'Accept': 'application/json',
            'X-Requested-With': 'XMLHttpRequest'
          },
          body: body.toString()
        })
          .then(function (resp) {
            return resp.json().catch(function () {
              return { ok: false, error: 'Unable to update your cart right now. Please try again.' };
            });
          })
          .then(function (data) {
            if (data && typeof data.csrf_token === 'string' && data.csrf_token !== '') {
              document.querySelectorAll('input[name="csrf_token"]').forEach(function (inp) {
                inp.value = data.csrf_token;
              });
            }
            onDone(data);
          })
          .catch(function () {
            onDone({ ok: false, error: 'Network error while updating your cart. Please try again.' });
          });
      }

      var coModal = document.getElementById('unit-checkout-modal');
      var openCoBtn = dockBtnEl || productsRoot.querySelector('[data-open-checkout-modal]');
      var orderFeedbackEl = productsRoot.querySelector('[data-unit-order-feedback]');

      if (coModal && openCoBtn) {
        var coTitle = coModal.querySelector('[data-co-modal-title]');
        var coStepReview = coModal.querySelector('[data-co-step="review"]');
        var coStepPayment = coModal.querySelector('[data-co-step="payment"]');
        var coTabsWrap = coModal.querySelector('.co-tabs');
        var coTabs = coModal.querySelectorAll('[data-co-tab]');
        var coItemsList = coModal.querySelector('[data-co-items-list]');
        var coDeliveryPanel = coModal.querySelector('[data-co-delivery-panel]');
        var coDeliveryReady = !coDeliveryPanel || coDeliveryPanel.getAttribute('data-co-delivery-ready') !== '0';
        var coReviewErr = coModal.querySelector('[data-co-review-error]');
        var coSubtotalEl = coModal.querySelector('[data-co-subtotal]');
        var coFeeRow = coModal.querySelector('[data-co-fee-row]');
        var coFeeEl = coModal.querySelector('[data-co-fee]');
        var coTotalEl = coModal.querySelector('[data-co-total]');
        var coNextBtn = coModal.querySelector('[data-co-next]');
        var coBackBtn = coModal.querySelector('[data-co-back]');
        var coConfirmBtn = coModal.querySelector('[data-co-confirm]');
        var coPayFulfillLabel = coModal.querySelector('[data-co-pay-fulfillment-label]');
        var coPayTotalEl = coModal.querySelector('[data-co-pay-total]');
        var coPayErr = coModal.querySelector('[data-co-pay-error]');
        var coPayOptions = coModal.querySelectorAll('[data-co-pay-option]');

        var deliveryFeeConfigured = productsRoot.getAttribute('data-delivery-fee-configured') === '1';
        var coBrgyCombo = coModal.querySelector('[data-co-barangay-combo]');
        var coBrgyHidden = coModal.querySelector('[data-co-field="barangay_id"]');
        var coBrgyInput = coModal.querySelector('[data-co-field="barangay"]');
        var coStreetEl = coModal.querySelector('[data-co-field="street"]');
        var coUnitNoEl = coModal.querySelector('[data-co-field="unit_no"]');
        var coOutsideNotice = coModal.querySelector('[data-co-outside-notice]');
        var coDeliveryTabBtn = coModal.querySelector('[data-co-tab="delivery"]');
        var coFulfillment = 'pickup';
        var coSelectedPayment = '';
        var coCurrentStep = 'review';
        var coStepTimer = null;
        var coBusy = false;

        function getCoSelectedBarangay() {
          if (!coBrgyCombo || typeof coBrgyCombo._getSelectedOption !== 'function') {
            return { opt: null, id: '', isOutside: false, fee: null };
          }
          var opt = coBrgyCombo._getSelectedOption();
          var idVal = coBrgyHidden ? (coBrgyHidden.value || '').trim() : '';
          var isOutside = Boolean((opt && opt.getAttribute('data-outside') === '1') || idVal === 'OUTSIDE');
          var feeAttr = opt && !isOutside ? opt.getAttribute('data-brgy-fee') : null;
          var feeNum = (feeAttr !== null && feeAttr !== '') ? (parseFloat(feeAttr) || 0) : null;
          return { opt: opt, id: idVal, isOutside: isOutside, fee: feeNum };
        }

        function generateFreshToken() {
          var chars = '0123456789abcdef';
          var out = '';
          for (var i = 0; i < 32; i++) {
            out += chars.charAt(Math.floor(Math.random() * chars.length));
          }
          return out;
        }

        function setCoError(el, msg) {
          if (!el) return;
          if (!msg) {
            el.textContent = '';
            el.setAttribute('hidden', '');
          } else {
            el.textContent = msg;
            el.removeAttribute('hidden');
          }
        }

        function computeFinalTotal() {
          var sub = Number(unitCartState.total || 0);
          var brgy = getCoSelectedBarangay();
          if (coFulfillment === 'delivery' && deliveryFeeConfigured && brgy.fee !== null) {
            return Math.round((sub + brgy.fee) * 100) / 100;
          }
          return Math.round(sub * 100) / 100;
        }

        function syncCoTotalsAndTabs() {
          var brgy = getCoSelectedBarangay();
          var streetReady = Boolean(coStreetEl && coStreetEl.value.trim() !== '');
          var brgyReady = Boolean(brgy.opt && brgy.id !== '' && !brgy.isOutside && brgy.fee !== null);

          if (coOutsideNotice) {
            if (brgy.isOutside) coOutsideNotice.removeAttribute('hidden');
            else coOutsideNotice.setAttribute('hidden', '');
          }
          if (coDeliveryTabBtn) {
            coDeliveryTabBtn.disabled = !deliveryFeeConfigured || brgy.isOutside;
          }
          if (brgy.isOutside && coFulfillment === 'delivery') {
            coFulfillment = 'pickup';
            setCoError(coReviewErr, 'Delivery is only available within our 35 supported Zamboanga City barangays. Switched to Pick-up.');
          }

          var isDelivery = coFulfillment === 'delivery';
          if (coTabsWrap) {
            coTabsWrap.setAttribute('data-co-active-tab', coFulfillment);
          }
          coTabs.forEach(function (tab) {
            var isSel = tab.getAttribute('data-co-tab') === coFulfillment;
            tab.classList.toggle('is-active', isSel);
            tab.setAttribute('aria-selected', isSel ? 'true' : 'false');
          });
          if (coDeliveryPanel) {
            if (coDeliveryReady) {
              coDeliveryPanel.removeAttribute('hidden');
              coDeliveryPanel.classList.toggle('is-disabled', !isDelivery);
              coDeliveryPanel.setAttribute('aria-disabled', isDelivery ? 'false' : 'true');
            } else if (isDelivery) {
              coDeliveryPanel.removeAttribute('hidden');
            } else {
              coDeliveryPanel.setAttribute('hidden', '');
            }
          }
          var disableAddress = !isDelivery;
          if (coBrgyInput) coBrgyInput.disabled = disableAddress;
          if (coStreetEl) coStreetEl.disabled = disableAddress;
          if (coUnitNoEl) coUnitNoEl.disabled = disableAddress;
          if (disableAddress && coBrgyCombo && typeof coBrgyCombo._closeList === 'function') {
            coBrgyCombo._closeList();
          }
          if (coFeeRow) {
            coFeeRow.classList.toggle('is-open', isDelivery);
            coFeeRow.setAttribute('aria-hidden', isDelivery ? 'false' : 'true');
          }
          if (coSubtotalEl) {
            coSubtotalEl.textContent = unitCartState.total_formatted || formatPeso(unitCartState.total);
          }
          if (coFeeEl) {
            if (!deliveryFeeConfigured) {
              coFeeEl.textContent = 'Unavailable';
            } else if (brgyReady) {
              coFeeEl.textContent = formatPeso(brgy.fee);
            } else {
              coFeeEl.textContent = 'Select barangay';
            }
          }
          var totalFmt = (coFulfillment === 'delivery' && !deliveryFeeConfigured)
            ? 'Unavailable'
            : formatPeso(computeFinalTotal());
          if (coTotalEl) coTotalEl.textContent = totalFmt;
          if (coPayTotalEl) coPayTotalEl.textContent = totalFmt;
          if (coPayFulfillLabel) {
            var cnt = unitCartState.count || 0;
            coPayFulfillLabel.textContent = (coFulfillment === 'delivery' ? 'Delivery' : 'Pick-up') +
              ' · ' + cnt + ' item' + (cnt === 1 ? '' : 's');
          }
          if (coNextBtn) {
            var blockNext = (unitCartState.count <= 0)
              || (coFulfillment === 'delivery' && (!deliveryFeeConfigured || !brgyReady || !streetReady));
            coNextBtn.disabled = blockNext;
          }
        }

        function clearCoStepAnimClasses(el) {
          if (!el) return;
          el.classList.remove('is-exiting-left', 'is-exiting-right', 'is-entering-right', 'is-entering-left');
        }

        function swapCoTitle(text, animate) {
          if (!coTitle) return;
          coTitle.textContent = text;
          if (!animate) return;
          coTitle.classList.remove('co-title-swap');
          void coTitle.offsetWidth;
          coTitle.classList.add('co-title-swap');
        }

        function showCoStep(stepName, animate) {
          var targetStep = stepName === 'payment' ? 'payment' : 'review';
          var isPayment = targetStep === 'payment';
          var outgoingEl = isPayment ? coStepReview : coStepPayment;
          var incomingEl = isPayment ? coStepPayment : coStepReview;
          var nextTitle = (isPayment ? 'Payment · ' : 'Checkout · ') + catalogUnitName;
          var prefersReducedMotion = Boolean(
            window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches
          );

          if (coStepTimer) {
            clearTimeout(coStepTimer);
            coStepTimer = null;
          }
          clearCoStepAnimClasses(coStepReview);
          clearCoStepAnimClasses(coStepPayment);

          var shouldAnimate = Boolean(animate) && !prefersReducedMotion && coCurrentStep !== targetStep && outgoingEl && !outgoingEl.hasAttribute('hidden');
          coCurrentStep = targetStep;

          if (!shouldAnimate) {
            if (coStepReview) {
              if (isPayment) coStepReview.setAttribute('hidden', '');
              else coStepReview.removeAttribute('hidden');
            }
            if (coStepPayment) {
              if (isPayment) coStepPayment.removeAttribute('hidden');
              else coStepPayment.setAttribute('hidden', '');
            }
            swapCoTitle(nextTitle, false);
            setCoError(coReviewErr, '');
            setCoError(coPayErr, '');
            syncCoTotalsAndTabs();
            return;
          }

          if (coBrgyCombo && typeof coBrgyCombo._closeList === 'function') {
            coBrgyCombo._closeList();
          }

          outgoingEl.classList.add(isPayment ? 'is-exiting-left' : 'is-exiting-right');
          coStepTimer = setTimeout(function () {
            coStepTimer = null;
            clearCoStepAnimClasses(outgoingEl);
            outgoingEl.setAttribute('hidden', '');

            if (incomingEl) {
              incomingEl.removeAttribute('hidden');
              clearCoStepAnimClasses(incomingEl);
              void incomingEl.offsetWidth;
              incomingEl.classList.add(isPayment ? 'is-entering-right' : 'is-entering-left');
              incomingEl.addEventListener('animationend', function onEnterDone() {
                incomingEl.removeEventListener('animationend', onEnterDone);
                clearCoStepAnimClasses(incomingEl);
              });
            }

            var modalBody = coModal.querySelector('.modal-body');
            if (modalBody && modalBody.scrollTop > 0) {
              modalBody.scrollTop = 0;
            }
            swapCoTitle(nextTitle, true);
            setCoError(coReviewErr, '');
            setCoError(coPayErr, '');
            syncCoTotalsAndTabs();
          }, 155);
        }

        function syncPaymentSelection() {
          coPayOptions.forEach(function (opt) {
            var val = opt.getAttribute('data-co-pay-option');
            var sel = !opt.disabled && val === coSelectedPayment;
            opt.classList.toggle('is-selected', sel);
            opt.setAttribute('aria-checked', sel ? 'true' : 'false');
          });
          if (coConfirmBtn) {
            coConfirmBtn.disabled = coBusy || coSelectedPayment === '' || unitCartState.count <= 0;
          }
        }

        function handleModalQtyStep(item, delta, rowEl) {
          if (coBusy) return;
          setCoError(coReviewErr, '');
          var nextQty = (item.quantity || 1) + delta;
          if (nextQty > 99) return;
          if (delta > 0 && typeof item.available === 'number' && nextQty > item.available) {
            setCoError(coReviewErr, 'Only ' + item.available + ' available in stock for ' + (item.product_name || 'this item') + '.');
            return;
          }

          var btns = rowEl ? rowEl.querySelectorAll('button') : [];
          btns.forEach(function (b) { b.disabled = true; });

          var endpoint = nextQty <= 0
            ? ('/cart/' + catalogUnitId + '/remove')
            : ('/cart/' + catalogUnitId + '/update');
          var params = nextQty <= 0
            ? { cart_item_id: String(item.cart_item_id) }
            : { cart_item_id: String(item.cart_item_id), quantity: String(nextQty) };

          runUnitCartPost(endpoint, params, function (data) {
            if (data && data.ok) {
              updateUnitCheckoutControls(catalogUnitId, data.count, data.general_count, data);
              return;
            }
            btns.forEach(function (b) { b.disabled = false; });
            setCoError(coReviewErr, (data && data.error) ? data.error : 'Unable to update quantity.');
          });
        }

        function renderCoItems() {
          if (!coItemsList) return;
          coItemsList.textContent = '';

          if (!unitCartState.items || unitCartState.items.length === 0) {
            var emptyEl = document.createElement('div');
            emptyEl.className = 'co-items-empty muted';
            emptyEl.textContent = 'Your cart is empty.';
            coItemsList.appendChild(emptyEl);
            syncCoTotalsAndTabs();
            return;
          }

          unitCartState.items.forEach(function (item) {
            var row = document.createElement('div');
            row.className = 'co-item-row';

            var thumb = document.createElement('img');
            thumb.className = 'co-item-thumb';
            thumb.src = item.image_url || '/assets/images/products/product-placeholder.svg';
            thumb.alt = item.product_name || '';
            row.appendChild(thumb);

            var info = document.createElement('div');
            info.className = 'co-item-info';

            var nameEl = document.createElement('div');
            nameEl.className = 'co-item-name';
            nameEl.textContent = item.product_name || 'Product';
            info.appendChild(nameEl);

            var priceEl = document.createElement('div');
            priceEl.className = 'caption tabular';
            priceEl.textContent = (item.selling_price_formatted || '') + ' · ' + (item.subtotal_formatted || '');
            info.appendChild(priceEl);

            if (!item.active) {
              var stErr = document.createElement('span');
              stErr.className = 'status err';
              stErr.textContent = 'Unavailable';
              info.appendChild(stErr);
            } else if (typeof item.available === 'number' && item.available < item.quantity) {
              var stWarn = document.createElement('span');
              stWarn.className = 'status warn tabular';
              stWarn.textContent = 'Only ' + item.available + ' available';
              info.appendChild(stWarn);
            }
            row.appendChild(info);

            var stepper = document.createElement('div');
            stepper.className = 'co-item-qty';

            var decBtn = document.createElement('button');
            decBtn.type = 'button';
            decBtn.className = 'co-qty-btn';
            decBtn.setAttribute('aria-label', 'Decrease quantity of ' + (item.product_name || 'item'));
            decBtn.textContent = '−';
            decBtn.addEventListener('click', function () {
              handleModalQtyStep(item, -1, row);
            });

            var qtySpan = document.createElement('span');
            qtySpan.className = 'co-qty-val tabular';
            qtySpan.textContent = String(item.quantity);

            var incBtn = document.createElement('button');
            incBtn.type = 'button';
            incBtn.className = 'co-qty-btn';
            incBtn.setAttribute('aria-label', 'Increase quantity of ' + (item.product_name || 'item'));
            incBtn.textContent = '+';
            if (item.quantity >= 99 || (typeof item.available === 'number' && item.quantity >= item.available)) {
              incBtn.disabled = true;
            }
            incBtn.addEventListener('click', function () {
              handleModalQtyStep(item, 1, row);
            });

            stepper.appendChild(decBtn);
            stepper.appendChild(qtySpan);
            stepper.appendChild(incBtn);
            row.appendChild(stepper);

            coItemsList.appendChild(row);
          });

          syncCoTotalsAndTabs();
        }

        renderCheckoutModalIfOpen = function () {
          if (coModal.open) {
            renderCoItems();
            syncPaymentSelection();
          }
        };

        coModal._beforeClose = function () {
          return !coBusy;
        };

        coTabs.forEach(function (tab) {
          tab.addEventListener('click', function () {
            if (coBusy) return;
            coFulfillment = tab.getAttribute('data-co-tab') === 'delivery' ? 'delivery' : 'pickup';
            setCoError(coReviewErr, '');
            syncCoTotalsAndTabs();
          });
        });

        coPayOptions.forEach(function (opt) {
          opt.addEventListener('click', function () {
            if (opt.disabled || coBusy) return;
            coSelectedPayment = opt.getAttribute('data-co-pay-option') || '';
            setCoError(coPayErr, '');
            syncPaymentSelection();
          });
        });

        if (coBrgyHidden) {
          coBrgyHidden.addEventListener('change', function () {
            setCoError(coReviewErr, '');
            syncCoTotalsAndTabs();
          });
        }
        if (coStreetEl) {
          coStreetEl.addEventListener('input', function () {
            setCoError(coReviewErr, '');
            syncCoTotalsAndTabs();
          });
        }

        openCoBtn.addEventListener('click', function () {
          if (openCoBtn.disabled || unitCartState.count <= 0) return;
          if (!isCustomerSignedIn) {
            openGuestSigninPrompt({
              mode: 'checkout',
              title: 'Sign in required for checkout',
              unitName: catalogUnitName,
              countText: unitCartState.count + ' item' + (unitCartState.count === 1 ? '' : 's'),
              signinHref: '/shop/' + catalogUnitId,
              triggerEl: openCoBtn
            });
            return;
          }
          openCheckoutModalAtStep('review');
        });

        function openCheckoutModalAtStep(initialStep) {
          coSelectedPayment = '';
          var enabledOpts = [];
          coPayOptions.forEach(function (o) {
            if (!o.disabled) enabledOpts.push(o);
          });
          if (enabledOpts.length === 1) {
            coSelectedPayment = enabledOpts[0].getAttribute('data-co-pay-option') || '';
          }
          renderCoItems();
          showCoStep(initialStep === 'payment' ? 'payment' : 'review', false);
          syncPaymentSelection();
          openDialogModal(coModal, openCoBtn);
        }

        try {
          var urlParams = new URLSearchParams(window.location.search);
          var autoCheckout = urlParams.get('checkout');
          if ((autoCheckout === 'payment' || autoCheckout === 'review') && isCustomerSignedIn && unitCartState.count > 0) {
            openCheckoutModalAtStep(autoCheckout);
            urlParams.delete('checkout');
            var cleanQuery = urlParams.toString();
            var cleanUrl = window.location.pathname + (cleanQuery ? ('?' + cleanQuery) : '') + window.location.hash;
            if (window.history && typeof window.history.replaceState === 'function') {
              window.history.replaceState(null, '', cleanUrl);
            }
          }
        } catch (e) {}

        if (coNextBtn) {
          coNextBtn.addEventListener('click', function () {
            if (coBusy || unitCartState.count <= 0) return;
            setCoError(coReviewErr, '');
            if (coFulfillment === 'delivery') {
              if (!deliveryFeeConfigured) {
                setCoError(coReviewErr, 'Delivery is currently unavailable for this store.');
                return;
              }
              var brgyCheck = getCoSelectedBarangay();
              var brgyEl = coModal.querySelector('[data-co-field="barangay"]');
              var streetEl = coModal.querySelector('[data-co-field="street"]');
              if (!brgyCheck.opt || !brgyCheck.id || brgyCheck.isOutside) {
                setCoError(coReviewErr, 'Please select a supported Zamboanga City Barangay.');
                if (brgyEl) brgyEl.focus();
                return;
              }
              if (!streetEl || !streetEl.value.trim()) {
                setCoError(coReviewErr, 'Please enter your Drive / Street (Dr. / St.).');
                if (streetEl) streetEl.focus();
                return;
              }
            }
            showCoStep('payment', true);
            syncPaymentSelection();
          });
        }

        if (coBackBtn) {
          coBackBtn.addEventListener('click', function () {
            if (coBusy) return;
            showCoStep('review', true);
          });
        }

        if (coConfirmBtn) {
          coConfirmBtn.addEventListener('click', function () {
            if (coBusy || !coSelectedPayment || unitCartState.count <= 0) return;
            setCoError(coPayErr, '');
            coBusy = true;
            coConfirmBtn.disabled = true;
            coConfirmBtn.classList.add('is-loading');
            coConfirmBtn.textContent = (coSelectedPayment === 'gcash' || coSelectedPayment === 'maya')
              ? ('Opening ' + (coSelectedPayment === 'maya' ? 'Maya' : 'GCash') + '…')
              : 'Confirming…';
            if (coBackBtn) coBackBtn.disabled = true;

            var isOnline = (coSelectedPayment === 'gcash' || coSelectedPayment === 'maya');
            var gwWin = null;
            if (isOnline) {
              try {
                gwWin = window.open('about:blank', '_blank');
                if (gwWin && gwWin.document) {
                  var bg = coSelectedPayment === 'maya' ? '#091b18' : '#0057e7';
                  var brand = coSelectedPayment === 'maya' ? 'Maya' : 'GCash';
                  gwWin.document.open();
                  gwWin.document.write(
                    '<!DOCTYPE html><html lang="en"><head><meta charset="UTF-8"><title>Connecting to ' + brand + '…</title>' +
                    '<style>body{margin:0;min-height:100vh;display:flex;flex-direction:column;font-family:system-ui,sans-serif;background:#eceff4;color:#1b2a4a}' +
                    '.h{height:96px;background:' + bg + ';display:flex;align-items:center;justify-content:center;color:#fff;font-size:1.4rem;font-weight:700}' +
                    '.b{margin:48px auto;background:#fff;padding:28px 36px;border-radius:10px;box-shadow:0 8px 24px rgba(15,23,42,.08);text-align:center;font-weight:600}</style>' +
                    '</head><body><div class="h">' + brand + '</div><div class="b">Preparing your secure ' + brand + ' payment link…</div></body></html>'
                  );
                  gwWin.document.close();
                }
              } catch (e) {
                gwWin = null;
              }
            }

            var brgySubmit = getCoSelectedBarangay();
            var streetRaw = ((coModal.querySelector('[data-co-field="street"]') || {}).value || '').trim();
            var unitNoRaw = ((coModal.querySelector('[data-co-field="unit_no"]') || {}).value || '').trim();

            var params = {
              fulfillment_method: coFulfillment,
              payment_method: coSelectedPayment,
              checkout_token: productsRoot.getAttribute('data-checkout-token') || generateFreshToken(),
              delivery_barangay_id: coFulfillment === 'delivery' ? brgySubmit.id : '',
              address_line1: coFulfillment === 'delivery' ? streetRaw : '',
              address_line2: coFulfillment === 'delivery' ? unitNoRaw : '',
              city: coFulfillment === 'delivery' ? 'Zamboanga City' : '',
              province: coFulfillment === 'delivery' ? 'Zamboanga del Sur' : '',
              postal_code: coFulfillment === 'delivery' ? '7000' : '',
              notes: ''
            };

            runUnitCartPost('/checkout/' + catalogUnitId, params, function (data) {
              coBusy = false;
              coConfirmBtn.classList.remove('is-loading');
              coConfirmBtn.textContent = 'Confirm';
              if (coBackBtn) coBackBtn.disabled = false;

              if (data && data.ok) {
                productsRoot.setAttribute('data-unit-unsaved', '0');
                productsRoot.setAttribute('data-checkout-token', generateFreshToken());

                if (isOnline && data.redirect_url) {
                  if (gwWin && !gwWin.closed) {
                    gwWin.location.href = data.redirect_url;
                    if (coModal.open) coModal.close();
                    if (data.attempt_url) {
                      window.location.href = data.attempt_url;
                      return;
                    }
                  }
                  window.location.href = data.redirect_url;
                  return;
                }

                // COD / Cash order confirmed
                updateUnitCheckoutControls(catalogUnitId, 0, data.general_count, {
                  cart_items: [],
                  cart_total: 0,
                  cart_total_formatted: formatPeso(0)
                });
                if (coModal.open) coModal.close();

                var confirmMsg = data.message || ('Order #' + (data.order_id || '') + ' confirmed! Thank you for your order.');
                if (orderFeedbackEl) {
                  orderFeedbackEl.textContent = '';
                  var msgNode = document.createElement('span');
                  msgNode.textContent = confirmMsg + ' ';
                  orderFeedbackEl.appendChild(msgNode);
                  if (data.order_url) {
                    var viewOrd = document.createElement('a');
                    viewOrd.href = data.order_url;
                    viewOrd.className = 'btn ghost btn-xs';
                    viewOrd.style.marginLeft = '0.5rem';
                    viewOrd.textContent = 'View order';
                    orderFeedbackEl.appendChild(viewOrd);
                  }
                  orderFeedbackEl.removeAttribute('hidden');
                  orderFeedbackEl.scrollIntoView({ behavior: reducedMotion ? 'auto' : 'smooth', block: 'nearest' });
                }
                showPageCartToast(confirmMsg, false, data.order_url || '/orders', 'View order');
                return;
              }

              if (gwWin && !gwWin.closed) {
                try { gwWin.close(); } catch (e) {}
              }
              syncPaymentSelection();
              var errText = (data && Array.isArray(data.errors) && data.errors.length)
                ? data.errors.join(' ')
                : ((data && data.error) ? data.error : 'Could not complete checkout. Please try again.');
              setCoError(coPayErr, errText);
            });
          });
        }
      }

      // Leave-page confirmation when navigating away from /shop/{bu} with unsaved items
      var leaveModal = document.getElementById('unit-leave-confirm');
      var leaveTitle = leaveModal ? leaveModal.querySelector('[data-unit-leave-title]') : null;
      var leaveMsg = leaveModal ? leaveModal.querySelector('[data-unit-leave-message]') : null;
      var leaveErr = leaveModal ? leaveModal.querySelector('[data-unit-leave-error]') : null;
      var leaveSaveBtn = leaveModal ? leaveModal.querySelector('[data-unit-leave-save]') : null;
      var leaveConfirmBtn = leaveModal ? leaveModal.querySelector('[data-unit-leave-confirm]') : null;
      var pendingLeaveHref = null;
      var leaveBusy = false;

      function setLeaveBusy(busy, activeAction) {
        leaveBusy = busy;
        if (leaveSaveBtn) {
          leaveSaveBtn.disabled = busy;
          leaveSaveBtn.classList.toggle('is-loading', busy && activeAction === 'save');
          leaveSaveBtn.textContent = (busy && activeAction === 'save') ? 'Saving…' : 'Save to cart';
        }
        if (leaveConfirmBtn) {
          leaveConfirmBtn.disabled = busy;
          leaveConfirmBtn.classList.toggle('is-loading', busy && activeAction === 'confirm');
          leaveConfirmBtn.textContent = (busy && activeAction === 'confirm') ? 'Removing…' : 'Confirm';
        }
      }

      function hasUnsavedUnitItems() {
        var cnt = parseInt(productsRoot.getAttribute('data-unit-count') || '0', 10) || 0;
        var unsaved = productsRoot.getAttribute('data-unit-unsaved') === '1';
        return isCustomerSignedIn && cnt > 0 && unsaved;
      }

      function openLeaveConfirm(targetHref) {
        if (!leaveModal) return;
        pendingLeaveHref = targetHref;
        var cnt = parseInt(productsRoot.getAttribute('data-unit-count') || '0', 10) || 0;
        if (leaveErr) {
          leaveErr.textContent = '';
          leaveErr.setAttribute('hidden', '');
        }
        setLeaveBusy(false, '');
        if (leaveTitle) {
          leaveTitle.textContent = 'Save your ' + catalogUnitName + ' cart?';
        }
        if (leaveMsg) {
          leaveMsg.textContent = 'Leaving this page will remove ' +
            (cnt === 1 ? 'the 1 item' : ('all ' + cnt + ' items')) +
            ' currently in your ' + catalogUnitName + ' cart. Choose Save to cart to keep ' +
            (cnt === 1 ? 'it' : 'them') + ' in your general cart, or Confirm to remove ' +
            (cnt === 1 ? 'it' : 'them') + ' and leave.';
        }
        if (!leaveModal.open && typeof leaveModal.showModal === 'function') {
          document.body.classList.add('has-modal-open');
          leaveModal.showModal();
          if (leaveSaveBtn && typeof leaveSaveBtn.focus === 'function') {
            setTimeout(function () { leaveSaveBtn.focus(); }, 40);
          }
        }
      }

      if (leaveModal) {
        leaveModal._beforeClose = function () {
          return !leaveBusy;
        };
        leaveModal.addEventListener('close', function () {
          if (!leaveBusy) {
            pendingLeaveHref = null;
          }
        });

        function handleLeaveChoice(action) {
          if (leaveBusy || !pendingLeaveHref) return;
          var destHref = pendingLeaveHref;
          if (leaveErr) {
            leaveErr.textContent = '';
            leaveErr.setAttribute('hidden', '');
          }
          setLeaveBusy(true, action);

          var endpoint = action === 'save'
            ? ('/cart/' + catalogUnitId + '/save')
            : ('/cart/' + catalogUnitId + '/clear');
          runUnitCartPost(endpoint, { flash: '1' }, function (data) {
            if (data && data.ok) {
              productsRoot.setAttribute('data-unit-unsaved', '0');
              updateUnitCheckoutControls(
                catalogUnitId,
                action === 'save' ? (data.count || 0) : 0,
                data.general_count,
                data
              );
              setLeaveBusy(false, '');
              pendingLeaveHref = null;
              if (leaveModal.open) leaveModal.close();
              window.location.href = destHref;
              return;
            }
            setLeaveBusy(false, '');
            if (leaveErr) {
              leaveErr.textContent = (data && data.error) ? data.error : 'Unable to update your cart. Please try again.';
              leaveErr.removeAttribute('hidden');
            }
          });
        }

        if (leaveSaveBtn) {
          leaveSaveBtn.addEventListener('click', function () {
            handleLeaveChoice('save');
          });
        }
        if (leaveConfirmBtn) {
          leaveConfirmBtn.addEventListener('click', function () {
            handleLeaveChoice('confirm');
          });
        }

        document.addEventListener('click', function (ev) {
          if (ev.defaultPrevented || ev.button !== 0 || ev.metaKey || ev.ctrlKey || ev.shiftKey || ev.altKey) {
            return;
          }
          if (!hasUnsavedUnitItems()) return;
          var link = ev.target && ev.target.closest ? ev.target.closest('a[href]') : null;
          if (!link) return;
          if (link.hasAttribute('download') || (link.getAttribute('target') && link.getAttribute('target') !== '_self')) {
            return;
          }
          var rawHref = link.getAttribute('href') || '';
          if (!rawHref || rawHref.charAt(0) === '#' || rawHref.indexOf('javascript:') === 0) {
            return;
          }
          var url;
          try {
            url = new URL(link.href, window.location.origin);
          } catch (e) {
            return;
          }
          if (url.origin !== window.location.origin) return;
          var p = url.pathname.replace(/\/+$/, '') || '/';
          if (p === '/checkout/' + catalogUnitId || p === '/shop/' + catalogUnitId || p.indexOf('/shop/' + catalogUnitId + '/') === 0) {
            return;
          }
          ev.preventDefault();
          openLeaveConfirm(link.href);
        });
      }
    }

    // Clicking a business unit card on /products navigates directly to its dedicated catalog page
    productsRoot.querySelectorAll('[data-unit-card][data-unit-href]').forEach(function (card) {
      card.addEventListener('click', function (ev) {
        if (ev.metaKey || ev.ctrlKey || ev.shiftKey || ev.altKey) return;
        if (ev.target && ev.target.closest && ev.target.closest('a[href]')) return;
        var href = card.getAttribute('data-unit-href');
        if (href) {
          window.location.href = href;
        }
      });
    });

    // Proceed to checkout button click handling on dedicated business unit catalog page
    productsRoot.querySelectorAll('[data-unit-checkout]').forEach(function (btn) {
      btn.addEventListener('click', function (ev) {
        ev.stopPropagation();
        var unitId = parseInt(btn.getAttribute('data-unit-checkout') || '0', 10);
        var count = parseInt(btn.getAttribute('data-unit-count') || '0', 10);
        if (!unitId || count <= 0 || btn.disabled) {
          return;
        }

        if (isCustomerSignedIn) {
          window.location.href = '/checkout/' + unitId;
          return;
        }

        var unitName = btn.getAttribute('data-unit-name') || 'this business unit';
        openGuestSigninPrompt({
          mode: 'checkout',
          title: 'Sign in required for checkout',
          unitName: unitName,
          countText: count + ' item' + (count === 1 ? '' : 's'),
          signinHref: '/checkout/' + unitId,
          triggerEl: btn
        });
      });
    });

    // Product Details Modal (opened by clicking any product card or its Add to cart button)
    var pdModal = document.getElementById('product-detail-modal');
    if (pdModal) {
      var pdTitle = pdModal.querySelector('[data-pd-title]');
      var pdImage = pdModal.querySelector('[data-pd-image]');
      var pdUnit = pdModal.querySelector('[data-pd-unit]');
      var pdStock = pdModal.querySelector('[data-pd-stock]');
      var pdPrice = pdModal.querySelector('[data-pd-price]');
      var pdDesc = pdModal.querySelector('[data-pd-description]');
      var pdFeedback = pdModal.querySelector('[data-pd-feedback]');
      var pdForm = pdModal.querySelector('[data-pd-form]');
      var pdBpId = pdModal.querySelector('[data-pd-bp-id]');
      var pdSource = pdModal.querySelector('[data-pd-source]');
      var pdQty = pdModal.querySelector('[data-pd-qty]');
      var pdSubmit = pdModal.querySelector('[data-pd-submit]');
      var pdSubmitLabel = pdModal.querySelector('[data-pd-submit-label]');
      var pdUnitNote = pdModal.querySelector('[data-pd-unit-note]');
      var pdSteppers = pdModal.querySelectorAll('[data-pd-step]');

      function showPdError(msg) {
        if (!pdFeedback) return;
        pdFeedback.textContent = msg;
        pdFeedback.removeAttribute('hidden');
      }

      function clearPdError() {
        if (!pdFeedback) return;
        pdFeedback.textContent = '';
        pdFeedback.setAttribute('hidden', '');
      }

      function openProductDetailModal(card, triggerEl) {
        if (!card) return;
        var bpId = parseInt(card.getAttribute('data-bp-id') || '0', 10);
        var unitId = parseInt(card.getAttribute('data-unit-id') || '0', 10);
        var unitName = card.getAttribute('data-unit-name') || '';
        var productName = card.getAttribute('data-product-name') || 'Product';
        var productDesc = (card.getAttribute('data-product-desc') || '').trim();
        var productPrice = card.getAttribute('data-product-price') || '';
        var productImage = card.getAttribute('data-product-image') || '/assets/images/products/product-placeholder.svg';
        var available = parseInt(card.getAttribute('data-product-available') || '0', 10);
        var category = (card.getAttribute('data-product-category') || '').trim();
        var inStock = available > 0;
        var maxQty = inStock ? Math.min(99, available) : 1;
        var inUnitContext = isDedicatedUnitCatalog && unitId === catalogUnitId;

        clearPdError();
        if (pdTitle) pdTitle.textContent = productName;
        if (pdImage) {
          pdImage.src = productImage;
          pdImage.alt = productName;
        }
        if (pdUnit) {
          pdUnit.textContent = category && category !== unitName ? (unitName + ' · ' + category) : unitName;
        }
        if (pdStock) {
          pdStock.className = 'status tabular ' + (!inStock ? 'err' : (available <= 5 ? 'warn' : 'ok'));
          pdStock.textContent = !inStock ? 'Out of stock' : (available + ' available');
        }
        if (pdPrice) pdPrice.textContent = productPrice;
        if (pdDesc) {
          pdDesc.textContent = productDesc !== '' ? productDesc : ('Available from ' + (unitName || 'PawCariño') + '.');
        }
        if (pdForm) {
          pdForm.setAttribute('action', '/cart/' + unitId + '/add');
          pdForm.setAttribute('data-unit-id', String(unitId));
          pdForm.setAttribute('data-unit-name', unitName);
          pdForm.setAttribute('data-product-name', productName);
          pdForm.setAttribute('data-product-available', String(available));
        }
        if (pdBpId) pdBpId.value = String(bpId);
        if (pdSource) pdSource.value = inUnitContext ? 'unit_page' : 'catalog';
        if (pdQty) {
          pdQty.value = '1';
          pdQty.min = '1';
          pdQty.max = String(maxQty);
          pdQty.disabled = !inStock;
        }
        pdSteppers.forEach(function (stepBtn) {
          stepBtn.disabled = !inStock;
        });
        if (pdSubmit) {
          pdSubmit.disabled = !inStock;
          pdSubmit.classList.remove('is-loading');
          pdSubmit.removeAttribute('aria-busy');
        }
        if (pdSubmitLabel) {
          pdSubmitLabel.textContent = inStock ? 'Add to cart' : 'Out of stock';
        }
        if (pdUnitNote) {
          pdUnitNote.textContent = !inStock
            ? 'This product is currently unavailable.'
            : (inUnitContext
              ? ('Adds to your ' + unitName + ' cart.')
              : ('Adds to your cart under ' + unitName + '.'));
        }

        openDialogModal(pdModal, triggerEl || card);
      }

      pdSteppers.forEach(function (stepBtn) {
        stepBtn.addEventListener('click', function () {
          if (!pdQty || pdQty.disabled) return;
          var delta = parseInt(stepBtn.getAttribute('data-pd-step') || '0', 10);
          var minVal = parseInt(pdQty.min || '1', 10) || 1;
          var maxVal = parseInt(pdQty.max || '99', 10) || 99;
          var curVal = parseInt(pdQty.value || '1', 10) || 1;
          var nextVal = Math.max(minVal, Math.min(maxVal, curVal + delta));
          pdQty.value = String(nextVal);
          clearPdError();
        });
      });

      productsRoot.addEventListener('click', function (ev) {
        if (ev.metaKey || ev.ctrlKey || ev.shiftKey || ev.altKey) return;
        var card = ev.target && ev.target.closest ? ev.target.closest('[data-product-card]') : null;
        if (!card || !productsRoot.contains(card)) return;
        ev.preventDefault();
        var trigger = ev.target && ev.target.closest ? (ev.target.closest('[data-product-open]') || card) : card;
        openProductDetailModal(card, trigger);
      });

      if (pdForm) {
        pdForm.addEventListener('submit', function (ev) {
          ev.preventDefault();
          if (pdForm._submitting) return;
          clearPdError();

          var unitId = parseInt(pdForm.getAttribute('data-unit-id') || '0', 10);
          var unitName = pdForm.getAttribute('data-unit-name') || 'business unit';
          var productName = pdForm.getAttribute('data-product-name') || 'this product';
          var available = parseInt(pdForm.getAttribute('data-product-available') || '0', 10);
          if (!unitId || available < 1 || !pdSubmit || pdSubmit.disabled) {
            showPdError('That product is currently out of stock.');
            return;
          }

          if (!isCustomerSignedIn) {
            var triggerRef = pdModal._triggerBtn || null;
            pdModal._triggerBtn = null;
            pdModal.close();
            var openUnitDlg = document.querySelector('dialog.unit-products-modal[open]');
            if (openUnitDlg) {
              openUnitDlg._triggerBtn = null;
              openUnitDlg.close();
            }
            openGuestSigninPrompt({
              mode: 'add',
              title: 'Sign in required',
              productName: productName,
              unitName: unitName,
              signinHref: '/login',
              triggerEl: triggerRef
            });
            return;
          }

          var maxQty = Math.min(99, available);
          var qtyVal = pdQty ? parseInt(pdQty.value || '0', 10) : 1;
          if (!qtyVal || qtyVal < 1 || qtyVal > 99) {
            showPdError('Enter a quantity between 1 and 99.');
            if (pdQty) pdQty.focus();
            return;
          }
          if (qtyVal > maxQty) {
            showPdError('Only ' + available + ' unit' + (available === 1 ? '' : 's') + ' currently available.');
            if (pdQty) pdQty.focus();
            return;
          }

          pdForm._submitting = true;
          pdSubmit.disabled = true;
          pdSubmit.classList.add('is-loading');
          pdSubmit.setAttribute('aria-busy', 'true');
          if (pdSubmitLabel) pdSubmitLabel.textContent = 'Adding…';

          var body = new URLSearchParams(new FormData(pdForm));
          fetch(pdForm.getAttribute('action'), {
            method: 'POST',
            headers: {
              'Content-Type': 'application/x-www-form-urlencoded',
              'Accept': 'application/json',
              'X-Requested-With': 'XMLHttpRequest'
            },
            body: body.toString()
          })
            .then(function (resp) {
              return resp.json().catch(function () {
                return { ok: false, error: 'Unable to update cart right now. Please try again.' };
              });
            })
            .then(function (data) {
              pdForm._submitting = false;
              pdSubmit.disabled = false;
              pdSubmit.classList.remove('is-loading');
              pdSubmit.removeAttribute('aria-busy');
              if (pdSubmitLabel) pdSubmitLabel.textContent = 'Add to cart';

              if (data && typeof data.csrf_token === 'string' && data.csrf_token !== '') {
                document.querySelectorAll('input[name="csrf_token"]').forEach(function (inp) {
                  inp.value = data.csrf_token;
                });
              }

              if (data && data.ok) {
                var nextCount = typeof data.count === 'number' ? data.count : 0;
                var nextGeneralCount = typeof data.general_count === 'number' ? data.general_count : undefined;
                if (isDedicatedUnitCatalog && unitId === catalogUnitId) {
                  productsRoot.setAttribute('data-unit-unsaved', data.unsaved_modal ? '1' : '0');
                }
                updateUnitCheckoutControls(unitId, nextCount, nextGeneralCount, data);
                pdModal.close();
                var qtyPrefix = qtyVal > 1 ? (qtyVal + ' × ') : '';
                var msg = 'Added ' + qtyPrefix + productName + ' to your ' + unitName + ' cart.';
                showUnitFeedback(unitId, msg, false, nextGeneralCount);
                return;
              }

              showPdError((data && data.error) ? data.error : 'Unable to add item to cart.');
            })
            .catch(function () {
              pdForm._submitting = false;
              pdSubmit.disabled = false;
              pdSubmit.classList.remove('is-loading');
              pdSubmit.removeAttribute('aria-busy');
              if (pdSubmitLabel) pdSubmitLabel.textContent = 'Add to cart';
              showPdError('Network error while updating your cart. Please try again.');
            });
        });
      }
    }

    // Add-to-Cart inside modals and product grid (legacy fallback forms if any)
    productsRoot.addEventListener('submit', function (ev) {
      var form = ev.target && ev.target.closest ? ev.target.closest('[data-unit-add-cart-form]') : null;
      if (!form || !productsRoot.contains(form)) return;
      ev.preventDefault();
      if (form._submitting) return;

        var unitId = parseInt(form.getAttribute('data-unit-id') || '0', 10);
        var submitBtn = form.querySelector('button[type="submit"]');
        var qtyInput = form.querySelector('input[name="quantity"]');
        if (!unitId || !submitBtn || submitBtn.disabled) return;

        if (!isCustomerSignedIn) {
          var parentModal = form.closest('dialog.modal');
          if (parentModal && parentModal.open) {
            parentModal._triggerBtn = null;
            parentModal.close();
          }
          var cardBrowseBtn = productsRoot.querySelector('[data-unit-card="' + unitId + '"] .unit-card-browse-btn');
          openGuestSigninPrompt({
            mode: 'add',
            title: 'Sign in required',
            productName: form.getAttribute('data-product-name') || 'this product',
            unitName: form.getAttribute('data-unit-name') || 'business unit',
            signinHref: '/login',
            triggerEl: cardBrowseBtn || submitBtn
          });
          return;
        }

        var qtyVal = qtyInput ? parseInt(qtyInput.value || '1', 10) : 1;
        if (!qtyVal || qtyVal < 1 || qtyVal > 99) {
          showUnitFeedback(unitId, 'Enter a quantity between 1 and 99.', true);
          if (qtyInput && qtyInput.type !== 'hidden') qtyInput.focus();
          return;
        }

        form._submitting = true;
        submitBtn.disabled = true;

        var body = new URLSearchParams(new FormData(form));
        fetch(form.getAttribute('action'), {
          method: 'POST',
          headers: {
            'Content-Type': 'application/x-www-form-urlencoded',
            'Accept': 'application/json',
            'X-Requested-With': 'XMLHttpRequest'
          },
          body: body.toString()
        })
          .then(function (resp) {
            return resp.json().catch(function () {
              return { ok: false, error: 'Unable to update cart right now. Please try again.' };
            });
          })
          .then(function (data) {
            form._submitting = false;
            submitBtn.disabled = false;

            if (data && typeof data.csrf_token === 'string' && data.csrf_token !== '') {
              productsRoot.querySelectorAll('input[name="csrf_token"]').forEach(function (inp) {
                inp.value = data.csrf_token;
              });
            }

            if (data && data.ok) {
              var nextCount = typeof data.count === 'number' ? data.count : 0;
              var nextGeneralCount = typeof data.general_count === 'number' ? data.general_count : undefined;
              updateUnitCheckoutControls(unitId, nextCount, nextGeneralCount);
              var prodName = form.getAttribute('data-product-name') || 'Item';
              var unitName = form.getAttribute('data-unit-name') || '';
              var toastMsg = unitName
                ? 'Added ' + prodName + ' to your ' + unitName + ' cart.'
                : 'Added ' + prodName + ' to your cart.';
              showUnitFeedback(unitId, toastMsg, false, nextGeneralCount);
              var btnTextSpan = submitBtn.querySelector('span');
              if (btnTextSpan) {
                var origText = btnTextSpan.getAttribute('data-orig-label') || btnTextSpan.textContent;
                btnTextSpan.setAttribute('data-orig-label', origText);
                btnTextSpan.textContent = 'Added!';
                clearTimeout(submitBtn._addedTimer);
                submitBtn._addedTimer = setTimeout(function () {
                  btnTextSpan.textContent = origText;
                }, 1500);
              }
              if (qtyInput && qtyInput.type !== 'hidden') qtyInput.value = '1';
              return;
            }

            var errMsg = (data && data.error) ? data.error : 'Unable to add item to cart.';
            showUnitFeedback(unitId, errMsg, true);
          })
          .catch(function () {
            form._submitting = false;
            submitBtn.disabled = false;
            showUnitFeedback(unitId, 'Network error while updating your cart. Please try again.', true);
          });
    });
  }

  // ---- Homepage: How PawCariño Works Scrolling Slideshow Walkthrough
  (function initHowItWorksWalkthrough() {
    var root = document.querySelector('[data-how-walkthrough]');
    if (!root) return;

    var scrollContainer = root.querySelector('[data-how-scroll]');
    var progressEl = root.querySelector('[data-how-progress]');
    var stepButtons = Array.prototype.slice.call(root.querySelectorAll('[data-how-step]'));
    var headlines = Array.prototype.slice.call(root.querySelectorAll('[data-how-headline]'));
    var scenes = Array.prototype.slice.call(root.querySelectorAll('[data-how-scene]'));
    var counterEl = root.querySelector('[data-how-counter]');
    var ctaEl = root.querySelector('.home-how-cta');
    var totalSteps = scenes.length;
    if (!scrollContainer || totalSteps !== 5 || headlines.length !== 5 || stepButtons.length !== 5) return;

    var AUTO_ADVANCE_IDLE_MS = 4000;
    var SLIDE_TWEEN_DURATION_MS = 640;
    var SNAP_DURATION_MS = 340;
    var SCROLL_SETTLE_DELAY_MS = 210;
    var SMOOTH_DAMPING = 11.5;
    var SCENE_TRAVEL_PCT = 105;
    var HEADLINE_TRAVEL_PCT = 48;
    var EASE_OUT = 'cubic-bezier(0.23, 1, 0.32, 1)';
    var REVEAL_EASE = 'cubic-bezier(0.22, 1, 0.36, 1)';
    var supportsWAAPI = typeof Element !== 'undefined' && typeof Element.prototype.animate === 'function';

    var motionQuery = window.matchMedia ? window.matchMedia('(prefers-reduced-motion: reduce)') : null;
    var isReduced = motionQuery ? motionQuery.matches : reducedMotion;
    var activeIndex = 0;
    var lastPlayedSceneIdx = -1;
    var renderedProgress = 0;
    var targetProgress = 0;
    var runToken = 0;
    var stepTimers = [];
    var activeAnims = [];
    var idleTimerId = null;
    var scrollSettleTimerId = null;
    var smoothRafId = null;
    var smoothLastTs = 0;
    var tweenRafId = null;
    var isProgrammaticTween = false;
    var isAutoTween = false;
    var isUserScrolling = false;
    var isSyncingScroll = false;
    var syncClearTimerId = null;
    var lastInputWasKeyboard = false;
    var isKeyboardFocused = false;
    var isCtaHovered = false;
    var lastPointerX = null;
    var lastPointerY = null;
    var lastPointerMoveMark = 0;

    function checkInViewport() {
      var rect = root.getBoundingClientRect();
      var vh = window.innerHeight || document.documentElement.clientHeight || 800;
      if (rect.height <= 0) return false;
      var visiblePx = Math.min(rect.bottom, vh) - Math.max(rect.top, 0);
      return visiblePx >= Math.min(rect.height * 0.12, 80);
    }

    var isSectionInView = checkInViewport();

    function getMaxScroll() {
      if (window.innerWidth <= 900) return 0;
      return Math.max(0, scrollContainer.scrollHeight - scrollContainer.clientHeight);
    }

    function setScrollTopSilent(topPx) {
      var maxScroll = getMaxScroll();
      if (maxScroll <= 0) return;
      var clamped = Math.max(0, Math.min(maxScroll, topPx));
      if (Math.abs(scrollContainer.scrollTop - clamped) < 0.5) return;
      isSyncingScroll = true;
      scrollContainer.scrollTop = clamped;
      if (syncClearTimerId !== null) clearTimeout(syncClearTimerId);
      syncClearTimerId = setTimeout(function () {
        syncClearTimerId = null;
        isSyncingScroll = false;
      }, 60);
    }

    function clearScrollSettleTimer() {
      if (scrollSettleTimerId !== null) {
        clearTimeout(scrollSettleTimerId);
        scrollSettleTimerId = null;
      }
    }

    function stopSmoothLoop() {
      if (smoothRafId !== null) {
        cancelAnimationFrame(smoothRafId);
        smoothRafId = null;
      }
      smoothLastTs = 0;
    }

    function cancelProgrammaticTween() {
      if (tweenRafId !== null) {
        cancelAnimationFrame(tweenRafId);
        tweenRafId = null;
      }
      isProgrammaticTween = false;
      isAutoTween = false;
    }

    function clearStepTimers() {
      for (var i = 0; i < stepTimers.length; i++) {
        clearTimeout(stepTimers[i]);
      }
      stepTimers = [];
    }

    function scheduleStep(token, fn, delay) {
      var id = setTimeout(function () {
        if (token !== runToken) return;
        fn();
      }, delay);
      stepTimers.push(id);
      return id;
    }

    function cancelActiveAnims() {
      for (var i = 0; i < activeAnims.length; i++) {
        try {
          activeAnims[i].cancel();
        } catch (err) {
          // ignore already-finished animations
        }
      }
      activeAnims = [];
    }

    function runAnim(el, keyframes, options, onDone) {
      if (!el || isReduced || !supportsWAAPI) {
        if (typeof onDone === 'function') onDone();
        return null;
      }
      var anim = el.animate(keyframes, options);
      activeAnims.push(anim);
      anim.onfinish = function () {
        var idx = activeAnims.indexOf(anim);
        if (idx !== -1) activeAnims.splice(idx, 1);
        if (typeof onDone === 'function') onDone();
        try {
          anim.cancel();
        } catch (err) {
          // ignore
        }
      };
      return anim;
    }

    function clearIdleTimer() {
      if (idleTimerId !== null) {
        clearTimeout(idleTimerId);
        idleTimerId = null;
      }
    }

    function canRunAutoAdvance() {
      return !isReduced &&
        isSectionInView &&
        !document.hidden &&
        !isKeyboardFocused &&
        !isCtaHovered &&
        !isProgrammaticTween &&
        !isUserScrolling;
    }

    function syncStepIndicators(idx, skipProgress) {
      for (var i = 0; i < stepButtons.length; i++) {
        var active = i === idx;
        var done = i < idx;
        stepButtons[i].classList.toggle('is-active', active);
        stepButtons[i].classList.toggle('is-done', done);
        stepButtons[i].setAttribute('aria-pressed', active ? 'true' : 'false');
        if (active) {
          stepButtons[i].setAttribute('aria-current', 'step');
        } else {
          stepButtons[i].removeAttribute('aria-current');
        }
      }
      if (progressEl && !skipProgress) {
        progressEl.style.transform = 'scaleX(' + ((idx + 1) / totalSteps).toFixed(4) + ')';
      }
      if (counterEl) {
        var nextLabel = 'Step ' + (idx + 1) + ' of ' + totalSteps;
        if (isReduced) {
          counterEl.textContent = nextLabel;
        } else {
          animateTextSwap(counterEl, nextLabel);
        }
      }
    }

    function setSubview(sceneEl, viewName, animate) {
      var views = Array.prototype.slice.call(sceneEl.querySelectorAll('[data-how-view]'));
      var prevView = null;
      var nextView = null;

      for (var i = 0; i < views.length; i++) {
        if (views[i].classList.contains('is-visible')) prevView = views[i];
        if (views[i].getAttribute('data-how-view') === viewName) nextView = views[i];
        views[i].classList.remove('is-exiting');
      }

      if (!nextView) return;
      if (!animate || isReduced || !supportsWAAPI || prevView === nextView) {
        for (var j = 0; j < views.length; j++) {
          views[j].classList.toggle('is-visible', views[j] === nextView);
        }
        return;
      }

      if (prevView) {
        prevView.classList.remove('is-visible');
        prevView.classList.add('is-exiting');
        runAnim(
          prevView,
          [
            { opacity: 1, transform: 'translate3d(0, 0, 0) scale(1)' },
            { opacity: 0, transform: 'translate3d(0, -10px, 0) scale(0.975)' }
          ],
          { duration: 180, easing: EASE_OUT, fill: 'forwards' },
          function () {
            prevView.classList.remove('is-exiting');
          }
        );
      }

      nextView.classList.add('is-visible');
      runAnim(
        nextView,
        [
          { opacity: 0, transform: 'translate3d(0, 20px, 0)' },
          { opacity: 1, transform: 'translate3d(0, 0, 0)' }
        ],
        { duration: 360, delay: 90, easing: REVEAL_EASE, fill: 'both' }
      );
    }

    function hideCursor(sceneEl) {
      var cursor = sceneEl.querySelector('[data-how-cursor]');
      if (!cursor) return;
      cursor.classList.remove('is-visible', 'is-clicking');
    }

    function placeCursorStart(sceneEl) {
      var frame = sceneEl.querySelector('[data-how-frame]');
      var cursor = sceneEl.querySelector('[data-how-cursor]');
      if (!frame || !cursor) return;
      var rect = frame.getBoundingClientRect();
      if (!rect.width || !rect.height) return;
      var x = rect.width * 0.78;
      var y = rect.height * 0.74;
      cursor.style.transition = 'none';
      cursor.style.transform = 'translate3d(' + x.toFixed(1) + 'px, ' + y.toFixed(1) + 'px, 0)';
      cursor.getBoundingClientRect();
      cursor.style.transition = '';
    }

    function moveCursorTo(sceneEl, targetKey) {
      var frame = sceneEl.querySelector('[data-how-frame]');
      var cursor = sceneEl.querySelector('[data-how-cursor]');
      var target = sceneEl.querySelector('[data-how-target="' + targetKey + '"]');
      if (!frame || !cursor || !target) return;
      var frameRect = frame.getBoundingClientRect();
      var targetRect = target.getBoundingClientRect();
      if (!frameRect.width || !targetRect.width) return;
      var x = (targetRect.left - frameRect.left) + (targetRect.width * 0.52);
      var y = (targetRect.top - frameRect.top) + (targetRect.height * 0.56);
      cursor.style.transform = 'translate3d(' + x.toFixed(1) + 'px, ' + y.toFixed(1) + 'px, 0)';
      cursor.classList.add('is-visible');
    }

    function clickTarget(token, sceneEl, targetKey, onDone) {
      var cursor = sceneEl.querySelector('[data-how-cursor]');
      var target = sceneEl.querySelector('[data-how-target="' + targetKey + '"]');
      if (cursor) cursor.classList.add('is-clicking');
      if (target) target.classList.add('is-pressed');
      scheduleStep(token, function () {
        if (cursor) cursor.classList.remove('is-clicking');
        if (target) target.classList.remove('is-pressed');
        if (typeof onDone === 'function') onDone();
      }, 150);
    }

    function resetScene(idx) {
      var sceneEl = scenes[idx];
      if (!sceneEl) return;
      hideCursor(sceneEl);

      sceneEl.querySelectorAll('.is-selected, .is-pressed, .is-added, .is-updated, .is-exiting').forEach(function (el) {
        el.classList.remove('is-selected', 'is-pressed', 'is-added', 'is-updated', 'is-exiting');
      });

      if (idx === 0) {
        setSubview(sceneEl, 'auth-email', false);
      } else if (idx === 1) {
        setSubview(sceneEl, 'pets-list', false);
        var weightEl = sceneEl.querySelector('[data-how-pet-weight]');
        if (weightEl) weightEl.textContent = '26.5';
      } else if (idx === 2) {
        setSubview(sceneEl, 'catalog', false);
        var cartCount = sceneEl.querySelector('[data-how-cart-count]');
        if (cartCount) cartCount.textContent = '0';
      } else if (idx === 3) {
        setSubview(sceneEl, 'menu', false);
      } else if (idx === 4) {
        setSubview(sceneEl, 'builder', false);
        var gCount = sceneEl.querySelector('[data-how-groom-count]');
        var gTotal = sceneEl.querySelector('[data-how-groom-total]');
        if (gCount) gCount.textContent = '0 services';
        if (gTotal) gTotal.textContent = '₱0.00';
      }
    }

    function cleanupInactiveScenes(keepIdx) {
      for (var i = 0; i < totalSteps; i++) {
        if (i !== keepIdx) {
          headlines[i].classList.remove('is-active', 'is-exiting');
          headlines[i].setAttribute('aria-hidden', 'true');
          scenes[i].classList.remove('is-active', 'is-exiting');
          resetScene(i);
        }
      }
    }

    // Horizontal scrolling slideshow:
    // Scroll down (p increases): outgoing moves LEFT (offset 0 -> -1), incoming enters from RIGHT (offset +1 -> 0)
    // Scroll up   (p decreases): outgoing moves RIGHT (offset 0 -> +1), incoming enters from LEFT (offset -1 -> 0)
    function applySlideFrame(i, offset) {
      var absOff = Math.abs(offset);
      var scene = scenes[i];
      var head = headlines[i];

      if (absOff >= 0.999) {
        scene.style.opacity = '0';
        scene.style.visibility = 'hidden';
        scene.style.transform = 'translate3d(' + (offset > 0 ? SCENE_TRAVEL_PCT : -SCENE_TRAVEL_PCT) + '%, 0, 0) scale(0.96)';
        scene.classList.remove('is-active', 'is-exiting');

        head.style.opacity = '0';
        head.style.visibility = 'hidden';
        head.style.transform = 'translate3d(' + (offset > 0 ? HEADLINE_TRAVEL_PCT : -HEADLINE_TRAVEL_PCT) + '%, 0, 0)';
        head.classList.remove('is-active', 'is-exiting');
        head.setAttribute('aria-hidden', 'true');
        return;
      }

      var smooth = 1 - (absOff * absOff * (3 - 2 * absOff));
      var sceneX = offset * SCENE_TRAVEL_PCT;
      var sceneScale = 0.96 + (0.04 * smooth);
      var sceneOpacity = Math.pow(smooth, 1.15);

      scene.style.visibility = 'visible';
      scene.style.opacity = sceneOpacity.toFixed(4);
      scene.style.transform = 'translate3d(' + sceneX.toFixed(2) + '%, 0, 0) scale(' + sceneScale.toFixed(4) + ')';
      scene.classList.toggle('is-active', absOff < 0.5);

      var headX = offset * HEADLINE_TRAVEL_PCT;
      var headOpacity = Math.pow(smooth, 1.35);
      head.style.visibility = 'visible';
      head.style.opacity = headOpacity.toFixed(4);
      head.style.transform = 'translate3d(' + headX.toFixed(2) + '%, 0, 0)';
      if (absOff < 0.5) {
        head.classList.add('is-active');
        head.removeAttribute('aria-hidden');
      } else {
        head.classList.remove('is-active');
        head.setAttribute('aria-hidden', 'true');
      }
    }

    function renderSlideshow(p) {
      var clamped = Math.max(0, Math.min(totalSteps - 1, p));
      for (var i = 0; i < totalSteps; i++) {
        applySlideFrame(i, i - clamped);
      }
      if (progressEl) {
        progressEl.style.transform = 'scaleX(' + ((clamped + 1) / totalSteps).toFixed(4) + ')';
      }
      var nearest = Math.max(0, Math.min(totalSteps - 1, Math.round(clamped)));
      if (nearest !== activeIndex) {
        activeIndex = nearest;
        syncStepIndicators(activeIndex, true);
      }
    }

    function renderDirectPair(fromIdx, toIdx, easedT, dir) {
      for (var i = 0; i < totalSteps; i++) {
        if (i === fromIdx) {
          applySlideFrame(i, -dir * easedT);
        } else if (i === toIdx) {
          applySlideFrame(i, dir * (1 - easedT));
        } else {
          applySlideFrame(i, 2);
        }
      }
      if (progressEl) {
        var fromScale = (fromIdx + 1) / totalSteps;
        var toScale = (toIdx + 1) / totalSteps;
        var curScale = fromScale + (toScale - fromScale) * easedT;
        progressEl.style.transform = 'scaleX(' + curScale.toFixed(4) + ')';
      }
      var visualIdx = easedT >= 0.5 ? toIdx : fromIdx;
      if (visualIdx !== activeIndex) {
        activeIndex = visualIdx;
        syncStepIndicators(activeIndex, true);
      }
    }

    function showStaticState(idx) {
      runToken++;
      clearStepTimers();
      clearScrollSettleTimer();
      stopSmoothLoop();
      cancelProgrammaticTween();
      cancelActiveAnims();
      isUserScrolling = false;
      var targetIdx = typeof idx === 'number' ? idx : activeIndex;
      targetIdx = Math.max(0, Math.min(totalSteps - 1, targetIdx));
      activeIndex = targetIdx;
      renderedProgress = targetIdx;
      targetProgress = targetIdx;
      lastPlayedSceneIdx = -1;
      syncStepIndicators(targetIdx, false);
      for (var i = 0; i < totalSteps; i++) {
        resetScene(i);
        headlines[i].style.opacity = '';
        headlines[i].style.visibility = '';
        headlines[i].style.transform = '';
        scenes[i].style.opacity = '';
        scenes[i].style.visibility = '';
        scenes[i].style.transform = '';
        headlines[i].classList.remove('is-exiting');
        scenes[i].classList.remove('is-exiting');
        if (i === targetIdx) {
          headlines[i].classList.add('is-active');
          headlines[i].removeAttribute('aria-hidden');
          scenes[i].classList.add('is-active');
        } else {
          headlines[i].classList.remove('is-active');
          headlines[i].setAttribute('aria-hidden', 'true');
          scenes[i].classList.remove('is-active');
        }
      }
      var maxScroll = getMaxScroll();
      if (maxScroll > 0) {
        setScrollTopSilent((targetIdx / (totalSteps - 1)) * maxScroll);
      }
    }

    function runScene(idx) {
      var token = ++runToken;
      clearStepTimers();
      lastPlayedSceneIdx = idx;
      if (isReduced || !isSectionInView || document.hidden) return;

      var sceneEl = scenes[idx];
      resetScene(idx);
      placeCursorStart(sceneEl);

      if (idx === 0) {
        // Step 1: Get Started — Email highlight -> Continue -> Password -> Account Active
        scheduleStep(token, function () {
          var emailInput = sceneEl.querySelector('[data-how-auth-email]');
          if (emailInput) emailInput.classList.add('is-updated');
          moveCursorTo(sceneEl, 'auth-continue');
        }, 300);

        scheduleStep(token, function () {
          clickTarget(token, sceneEl, 'auth-continue', function () {
            setSubview(sceneEl, 'auth-password', true);
          });
        }, 900);

        scheduleStep(token, function () {
          var passInput = sceneEl.querySelector('[data-how-auth-pass]');
          if (passInput) passInput.classList.add('is-updated');
          moveCursorTo(sceneEl, 'auth-signin');
        }, 1680);

        scheduleStep(token, function () {
          clickTarget(token, sceneEl, 'auth-signin', function () {
            setSubview(sceneEl, 'done', true);
            hideCursor(sceneEl);
          });
        }, 2380);
      } else if (idx === 1) {
        // Step 2: Your Pets' Information — My Pets -> Edit Profile -> Saved
        scheduleStep(token, function () {
          moveCursorTo(sceneEl, 'pet-edit');
        }, 300);

        scheduleStep(token, function () {
          clickTarget(token, sceneEl, 'pet-edit', function () {
            var petCard = sceneEl.querySelector('[data-how-pet="1"]');
            if (petCard) petCard.classList.add('is-selected');
          });
        }, 900);

        scheduleStep(token, function () {
          setSubview(sceneEl, 'pets-edit', true);
        }, 1240);

        scheduleStep(token, function () {
          var weightEl = sceneEl.querySelector('[data-how-pet-weight]');
          if (weightEl) {
            weightEl.textContent = '27.0';
            weightEl.classList.add('is-updated');
          }
          moveCursorTo(sceneEl, 'pet-save');
        }, 1820);

        scheduleStep(token, function () {
          clickTarget(token, sceneEl, 'pet-save', function () {
            setSubview(sceneEl, 'done', true);
            hideCursor(sceneEl);
          });
        }, 2520);
      } else if (idx === 2) {
        // Step 3: Shop for Your Pets — Browse -> Add to Cart -> Checkout -> Order Confirmed
        scheduleStep(token, function () {
          moveCursorTo(sceneEl, 'store-add');
        }, 280);

        scheduleStep(token, function () {
          clickTarget(token, sceneEl, 'store-add', function () {
            var prodCard = sceneEl.querySelector('[data-how-product="1"]');
            var addBtn = sceneEl.querySelector('[data-how-target="store-add"]');
            var cartPill = sceneEl.querySelector('[data-how-target="store-cart"]');
            var cartCount = sceneEl.querySelector('[data-how-cart-count]');
            if (prodCard) prodCard.classList.add('is-selected');
            if (addBtn) addBtn.classList.add('is-added');
            if (cartPill) cartPill.classList.add('is-updated');
            if (cartCount) cartCount.textContent = '1';
          });
        }, 840);

        scheduleStep(token, function () {
          moveCursorTo(sceneEl, 'store-cart');
        }, 1340);

        scheduleStep(token, function () {
          clickTarget(token, sceneEl, 'store-cart', function () {
            setSubview(sceneEl, 'checkout', true);
          });
        }, 1860);

        scheduleStep(token, function () {
          moveCursorTo(sceneEl, 'store-place');
        }, 2380);

        scheduleStep(token, function () {
          clickTarget(token, sceneEl, 'store-place', function () {
            setSubview(sceneEl, 'done', true);
            hideCursor(sceneEl);
          });
        }, 2960);
      } else if (idx === 3) {
        // Step 4: Veterinary Care — Service -> Date & Time -> Request Submitted
        scheduleStep(token, function () {
          moveCursorTo(sceneEl, 'vet-service');
        }, 280);

        scheduleStep(token, function () {
          clickTarget(token, sceneEl, 'vet-service', function () {
            var svc = sceneEl.querySelector('[data-how-target="vet-service"]');
            if (svc) svc.classList.add('is-selected');
          });
        }, 800);

        scheduleStep(token, function () {
          setSubview(sceneEl, 'schedule', true);
        }, 1120);

        scheduleStep(token, function () {
          moveCursorTo(sceneEl, 'vet-date');
        }, 1480);

        scheduleStep(token, function () {
          clickTarget(token, sceneEl, 'vet-date', function () {
            var d = sceneEl.querySelector('[data-how-target="vet-date"]');
            if (d) d.classList.add('is-selected');
          });
        }, 1900);

        scheduleStep(token, function () {
          moveCursorTo(sceneEl, 'vet-time');
        }, 2120);

        scheduleStep(token, function () {
          clickTarget(token, sceneEl, 'vet-time', function () {
            var t = sceneEl.querySelector('[data-how-target="vet-time"]');
            if (t) t.classList.add('is-selected');
          });
        }, 2540);

        scheduleStep(token, function () {
          moveCursorTo(sceneEl, 'vet-submit');
        }, 2760);

        scheduleStep(token, function () {
          clickTarget(token, sceneEl, 'vet-submit', function () {
            setSubview(sceneEl, 'done', true);
            hideCursor(sceneEl);
          });
        }, 3220);
      } else {
        // Step 5: Grooming Services — Multi-Service + Slot -> Request Sent
        scheduleStep(token, function () {
          moveCursorTo(sceneEl, 'groom-svc-1');
        }, 280);

        scheduleStep(token, function () {
          clickTarget(token, sceneEl, 'groom-svc-1', function () {
            var s1 = sceneEl.querySelector('[data-how-target="groom-svc-1"]');
            var gCount = sceneEl.querySelector('[data-how-groom-count]');
            var gTotal = sceneEl.querySelector('[data-how-groom-total]');
            if (s1) s1.classList.add('is-selected');
            if (gCount) gCount.textContent = '1 service';
            if (gTotal) gTotal.textContent = '₱55.00';
          });
        }, 800);

        scheduleStep(token, function () {
          moveCursorTo(sceneEl, 'groom-svc-2');
        }, 1140);

        scheduleStep(token, function () {
          clickTarget(token, sceneEl, 'groom-svc-2', function () {
            var s2 = sceneEl.querySelector('[data-how-target="groom-svc-2"]');
            var gCount = sceneEl.querySelector('[data-how-groom-count]');
            var gTotal = sceneEl.querySelector('[data-how-groom-total]');
            if (s2) s2.classList.add('is-selected');
            if (gCount) gCount.textContent = '2 services';
            if (gTotal) gTotal.textContent = '₱63.00';
          });
        }, 1640);

        scheduleStep(token, function () {
          moveCursorTo(sceneEl, 'groom-slot');
        }, 1960);

        scheduleStep(token, function () {
          clickTarget(token, sceneEl, 'groom-slot', function () {
            var slot = sceneEl.querySelector('[data-how-target="groom-slot"]');
            if (slot) slot.classList.add('is-selected');
          });
        }, 2420);

        scheduleStep(token, function () {
          moveCursorTo(sceneEl, 'groom-submit');
        }, 2680);

        scheduleStep(token, function () {
          clickTarget(token, sceneEl, 'groom-submit', function () {
            setSubview(sceneEl, 'done', true);
            hideCursor(sceneEl);
          });
        }, 3180);
      }
    }

    function easeInOutCubic(t) {
      return t < 0.5 ? 4 * t * t * t : 1 - Math.pow(-2 * t + 2, 3) / 2;
    }

    function easeOutCubic(t) {
      return 1 - Math.pow(1 - t, 3);
    }

    function scheduleIdleAutoAdvance() {
      clearIdleTimer();
      if (!canRunAutoAdvance()) return;
      idleTimerId = setTimeout(function () {
        idleTimerId = null;
        if (!canRunAutoAdvance()) return;
        var nextIdx = (activeIndex + 1) % totalSteps;
        transitionToStep(nextIdx, true);
      }, AUTO_ADVANCE_IDLE_MS);
    }

    function resetIdleCountdown() {
      clearIdleTimer();
      scheduleIdleAutoAdvance();
    }

    function finishStepLanding(targetIdx) {
      activeIndex = targetIdx;
      renderedProgress = targetIdx;
      targetProgress = targetIdx;
      isProgrammaticTween = false;
      isAutoTween = false;
      renderSlideshow(targetIdx);
      syncStepIndicators(targetIdx, false);
      var maxScroll = getMaxScroll();
      if (maxScroll > 0) {
        setScrollTopSilent((targetIdx / (totalSteps - 1)) * maxScroll);
      }
      runScene(targetIdx);
      scheduleIdleAutoAdvance();
    }

    function transitionToStep(targetIdx, fromAuto) {
      if (targetIdx < 0 || targetIdx >= totalSteps) return;
      clearIdleTimer();
      clearScrollSettleTimer();
      stopSmoothLoop();
      cancelProgrammaticTween();

      if (isReduced) {
        showStaticState(targetIdx);
        return;
      }

      var fromIdx = activeIndex;
      if (fromIdx === targetIdx && Math.abs(renderedProgress - targetIdx) < 0.01) {
        runScene(targetIdx);
        scheduleIdleAutoAdvance();
        return;
      }

      runToken++;
      clearStepTimers();
      cancelActiveAnims();
      resetScene(targetIdx);

      var dir = (fromIdx === totalSteps - 1 && targetIdx === 0)
        ? 1
        : (targetIdx >= fromIdx ? 1 : -1);
      var maxScroll = getMaxScroll();
      var startScroll = scrollContainer.scrollTop;
      var endScroll = maxScroll > 0 ? (targetIdx / (totalSteps - 1)) * maxScroll : 0;
      var startTime = performance.now();

      isProgrammaticTween = true;
      isAutoTween = Boolean(fromAuto);

      function stepTween(now) {
        var raw = Math.min(1, (now - startTime) / SLIDE_TWEEN_DURATION_MS);
        var eased = easeInOutCubic(raw);

        renderDirectPair(fromIdx, targetIdx, eased, dir);
        if (maxScroll > 0 && !(fromIdx === totalSteps - 1 && targetIdx === 0)) {
          setScrollTopSilent(startScroll + (endScroll - startScroll) * eased);
        }

        if (raw < 1) {
          tweenRafId = requestAnimationFrame(stepTween);
        } else {
          tweenRafId = null;
          finishStepLanding(targetIdx);
        }
      }

      tweenRafId = requestAnimationFrame(stepTween);
    }

    function snapScrollToNearestStep() {
      var snappedIdx = Math.max(0, Math.min(totalSteps - 1, Math.round(targetProgress)));
      var maxScroll = getMaxScroll();

      if (isReduced || maxScroll <= 0) {
        isUserScrolling = false;
        if (isReduced) {
          showStaticState(snappedIdx);
        } else {
          finishStepLanding(snappedIdx);
        }
        return;
      }

      var startScroll = scrollContainer.scrollTop;
      var endScroll = (snappedIdx / (totalSteps - 1)) * maxScroll;

      if (Math.abs(endScroll - startScroll) < 2 && Math.abs(renderedProgress - snappedIdx) < 0.015) {
        isUserScrolling = false;
        targetProgress = snappedIdx;
        renderedProgress = snappedIdx;
        renderSlideshow(snappedIdx);
        if (lastPlayedSceneIdx !== snappedIdx) {
          runScene(snappedIdx);
        }
        scheduleIdleAutoAdvance();
        return;
      }

      stopSmoothLoop();
      cancelProgrammaticTween();
      isProgrammaticTween = true;
      isAutoTween = false;
      var startTime = performance.now();
      var startP = renderedProgress;

      function snapFrame(now) {
        var raw = Math.min(1, (now - startTime) / SNAP_DURATION_MS);
        var eased = easeOutCubic(raw);
        var p = startP + (snappedIdx - startP) * eased;
        renderedProgress = p;
        targetProgress = p;
        renderSlideshow(p);
        setScrollTopSilent(startScroll + (endScroll - startScroll) * eased);

        if (raw < 1) {
          tweenRafId = requestAnimationFrame(snapFrame);
        } else {
          tweenRafId = null;
          isUserScrolling = false;
          isProgrammaticTween = false;
          renderedProgress = snappedIdx;
          targetProgress = snappedIdx;
          renderSlideshow(snappedIdx);
          syncStepIndicators(snappedIdx, false);
          if (lastPlayedSceneIdx !== snappedIdx) {
            runScene(snappedIdx);
          }
          scheduleIdleAutoAdvance();
        }
      }

      tweenRafId = requestAnimationFrame(snapFrame);
    }

    function ensureSmoothLoop() {
      if (smoothRafId !== null) return;
      smoothLastTs = performance.now();

      function tick(now) {
        var dt = Math.min(0.05, Math.max(0.001, (now - smoothLastTs) / 1000));
        smoothLastTs = now;
        var alpha = 1 - Math.exp(-dt * SMOOTH_DAMPING);
        var diff = targetProgress - renderedProgress;

        if (Math.abs(diff) < 0.0008) {
          renderedProgress = targetProgress;
          renderSlideshow(renderedProgress);
          smoothRafId = null;
          return;
        }

        renderedProgress += diff * alpha;
        renderSlideshow(renderedProgress);
        smoothRafId = requestAnimationFrame(tick);
      }

      smoothRafId = requestAnimationFrame(tick);
    }

    function onContainerScroll() {
      if (isSyncingScroll) return;
      var maxScroll = getMaxScroll();
      if (maxScroll <= 0) return;

      // Manual scroll immediately takes priority over any running automatic or snap transition
      cancelProgrammaticTween();
      clearIdleTimer();
      isUserScrolling = true;

      var nextProgress = (scrollContainer.scrollTop / maxScroll) * (totalSteps - 1);
      targetProgress = Math.max(0, Math.min(totalSteps - 1, nextProgress));

      if (isReduced) {
        var nearest = Math.max(0, Math.min(totalSteps - 1, Math.round(targetProgress)));
        if (nearest !== activeIndex) {
          showStaticState(nearest);
        }
      } else {
        ensureSmoothLoop();
      }

      clearScrollSettleTimer();
      scrollSettleTimerId = setTimeout(function () {
        scrollSettleTimerId = null;
        snapScrollToNearestStep();
      }, SCROLL_SETTLE_DELAY_MS);
    }

    function pauseWalkthrough() {
      runToken++;
      clearStepTimers();
      clearIdleTimer();
      clearScrollSettleTimer();
      stopSmoothLoop();
      cancelProgrammaticTween();
      cancelActiveAnims();
      isUserScrolling = false;
      lastPlayedSceneIdx = -1;
      renderedProgress = activeIndex;
      targetProgress = activeIndex;
      if (isReduced) {
        showStaticState(activeIndex);
      } else {
        renderSlideshow(activeIndex);
      }
    }

    // Track input modality so mouse clicks on step buttons do not trap keyboard focus state
    document.addEventListener('keydown', function (e) {
      if (e.key === 'Tab' || e.key === 'ArrowDown' || e.key === 'ArrowUp' || e.key === 'ArrowLeft' || e.key === 'ArrowRight' || e.key === 'Home' || e.key === 'End') {
        lastInputWasKeyboard = true;
      }
    }, true);

    document.addEventListener('pointerdown', function () {
      lastInputWasKeyboard = false;
      if (isKeyboardFocused) {
        isKeyboardFocused = false;
        scheduleIdleAutoAdvance();
      }
    }, true);

    // Native desktop scroll drives the smooth scrolling slideshow; wheel instantly preempts any auto tween
    scrollContainer.addEventListener('wheel', function () {
      isSyncingScroll = false;
      if (syncClearTimerId !== null) {
        clearTimeout(syncClearTimerId);
        syncClearTimerId = null;
      }
      if (isProgrammaticTween) {
        cancelProgrammaticTween();
      }
      clearIdleTimer();
    }, { passive: true });

    scrollContainer.addEventListener('scroll', onContainerScroll, { passive: true });

    // Direct step clicks & keyboard navigation (Arrow keys / Home / End)
    stepButtons.forEach(function (btn, idx) {
      btn.addEventListener('click', function () {
        lastInputWasKeyboard = false;
        isKeyboardFocused = false;
        transitionToStep(idx, false);
      });

      btn.addEventListener('keydown', function (e) {
        var next = null;
        if (e.key === 'ArrowDown' || e.key === 'ArrowRight') {
          next = (idx + 1) % totalSteps;
        } else if (e.key === 'ArrowUp' || e.key === 'ArrowLeft') {
          next = (idx + totalSteps - 1) % totalSteps;
        } else if (e.key === 'Home') {
          next = 0;
        } else if (e.key === 'End') {
          next = totalSteps - 1;
        }
        if (next !== null) {
          e.preventDefault();
          lastInputWasKeyboard = true;
          isKeyboardFocused = true;
          stepButtons[next].focus();
          transitionToStep(next, false);
        }
      });
    });

    // Real pointer movement (>= 4px) resets the 4-second inactivity countdown; stationary cursor stays idle
    root.addEventListener('pointermove', function (e) {
      if (lastPointerX !== null && lastPointerY !== null) {
        var dx = Math.abs(e.clientX - lastPointerX);
        var dy = Math.abs(e.clientY - lastPointerY);
        if (dx < 4 && dy < 4) return;
      }
      lastPointerX = e.clientX;
      lastPointerY = e.clientY;
      var now = Date.now();
      if (now - lastPointerMoveMark < 220) return;
      lastPointerMoveMark = now;
      if (!isProgrammaticTween && !isUserScrolling) {
        resetIdleCountdown();
      }
    }, { passive: true });

    root.addEventListener('touchstart', function () {
      if (!isProgrammaticTween) {
        resetIdleCountdown();
      }
    }, { passive: true });

    // Pause auto-advance while hovering directly over the Get Started CTA
    if (ctaEl) {
      ctaEl.addEventListener('mouseenter', function () {
        isCtaHovered = true;
        clearIdleTimer();
      });
      ctaEl.addEventListener('mouseleave', function () {
        isCtaHovered = false;
        scheduleIdleAutoAdvance();
      });
    }

    // Pause while genuine keyboard focus is inside the walkthrough
    root.addEventListener('focusin', function (e) {
      var isKb = lastInputWasKeyboard;
      if (!isKb && e.target && typeof e.target.matches === 'function') {
        try {
          isKb = e.target.matches(':focus-visible');
        } catch (err) {
          isKb = false;
        }
      }
      if (isKb) {
        isKeyboardFocused = true;
        clearIdleTimer();
      }
    });

    root.addEventListener('focusout', function (e) {
      if (!root.contains(e.relatedTarget) && isKeyboardFocused) {
        isKeyboardFocused = false;
        scheduleIdleAutoAdvance();
      }
    });

    // Pause when section leaves viewport; resume + start 4s idle countdown when visible
    function handleVisibilityState(inView) {
      if (inView === isSectionInView) return;
      isSectionInView = inView;
      if (isSectionInView) {
        if (!isReduced && !document.hidden && !isProgrammaticTween && !isUserScrolling) {
          renderSlideshow(activeIndex);
          runScene(activeIndex);
          scheduleIdleAutoAdvance();
        }
      } else {
        pauseWalkthrough();
      }
    }

    if (typeof IntersectionObserver === 'function') {
      var io = new IntersectionObserver(function (entries) {
        for (var i = 0; i < entries.length; i++) {
          if (entries[i].target === root) {
            handleVisibilityState(entries[i].isIntersecting && entries[i].intersectionRatio >= 0.08);
          }
        }
      }, { threshold: [0, 0.08, 0.25] });
      io.observe(root);
    }

    // Sync scroll position on viewport resize (desktop <-> mobile)
    window.addEventListener('resize', function () {
      var maxScroll = getMaxScroll();
      if (maxScroll > 0 && !isUserScrolling && !isProgrammaticTween) {
        setScrollTopSilent((activeIndex / (totalSteps - 1)) * maxScroll);
      }
    }, { passive: true });

    document.addEventListener('visibilitychange', function () {
      if (document.hidden) {
        pauseWalkthrough();
      } else {
        isSectionInView = checkInViewport();
        if (isSectionInView && !isReduced && !isProgrammaticTween) {
          renderSlideshow(activeIndex);
          runScene(activeIndex);
          scheduleIdleAutoAdvance();
        }
      }
    });

    if (motionQuery && typeof motionQuery.addEventListener === 'function') {
      motionQuery.addEventListener('change', function (e) {
        isReduced = e.matches;
        if (isReduced) {
          pauseWalkthrough();
          showStaticState(activeIndex);
        } else if (isSectionInView && !document.hidden) {
          renderSlideshow(activeIndex);
          runScene(activeIndex);
          scheduleIdleAutoAdvance();
        }
      });
    }

    syncStepIndicators(0, false);
    if (isReduced) {
      showStaticState(0);
    } else {
      renderSlideshow(0);
      if (isSectionInView && !document.hidden) {
        runScene(0);
        scheduleIdleAutoAdvance();
      }
    }
  })();

  // =========================================================================
  // Global Shared UI Foundation: Reveals, Popovers, Drawers, Toasts, Flashes
  // =========================================================================
  (function initGlobalUiFoundation() {
    // 1. Sync aria-current="page" on active topbar nav links for screen readers
    document.querySelectorAll('.topbar nav a.is-current:not([aria-current])').forEach(function (link) {
      link.setAttribute('aria-current', 'page');
    });

    // 2. Dismissible flash / alert banners
    document.addEventListener('click', function (ev) {
      var btn = ev.target && ev.target.closest ? ev.target.closest('[data-flash-dismiss]') : null;
      if (!btn) return;
      var banner = btn.closest('.flash, .alert');
      if (!banner) return;
      if (reducedMotion) {
        banner.remove();
        return;
      }
      banner.classList.add('is-dismissing');
      setTimeout(function () {
        if (banner.parentNode) banner.remove();
      }, 200);
    });

    // 3. Opt-in content reveals ([data-reveal], [data-reveal-stagger])
    //    Guidelines: opacity 0->1, 20px translateY, 550ms, 100ms sibling stagger
    var revealNodes = Array.prototype.slice.call(document.querySelectorAll('[data-reveal]'));
    if (revealNodes.length > 0) {
      document.querySelectorAll('[data-reveal-stagger]').forEach(function (group) {
        var step = parseInt(group.getAttribute('data-reveal-stagger') || '100', 10);
        if (isNaN(step) || step < 0) step = 100;
        var items = group.querySelectorAll(':scope > [data-reveal]');
        items.forEach(function (el, idx) {
          if (!el.style.getPropertyValue('--reveal-delay')) {
            el.style.setProperty('--reveal-delay', Math.min(idx * step, 500) + 'ms');
          }
        });
      });

      if (reducedMotion || typeof window.IntersectionObserver !== 'function') {
        revealNodes.forEach(function (el) { el.classList.add('is-revealed'); });
      } else {
        document.documentElement.classList.add('js-reveal-ready');
        var io = new IntersectionObserver(function (entries, obs) {
          entries.forEach(function (entry) {
            if (entry.isIntersecting) {
              entry.target.classList.add('is-revealed');
              obs.unobserve(entry.target);
            }
          });
        }, { threshold: 0.08, rootMargin: '0px 0px -24px 0px' });
        revealNodes.forEach(function (el) { io.observe(el); });
      }
    }

    // 4. Shared origin-aware popovers ([data-popover-trigger="id"])
    function closeAllPopovers(exceptPanel) {
      document.querySelectorAll('[data-popover]:not([hidden])').forEach(function (panel) {
        if (panel === exceptPanel) return;
        panel.setAttribute('hidden', '');
        var trig = document.querySelector('[data-popover-trigger="' + panel.id + '"]');
        if (trig) trig.setAttribute('aria-expanded', 'false');
      });
    }

    document.addEventListener('click', function (ev) {
      var trigger = ev.target && ev.target.closest ? ev.target.closest('[data-popover-trigger]') : null;
      if (trigger) {
        var targetId = trigger.getAttribute('data-popover-trigger');
        var panel = targetId ? document.getElementById(targetId) : null;
        if (!panel) return;
        ev.stopPropagation();
        var willOpen = panel.hasAttribute('hidden');
        closeAllPopovers(willOpen ? panel : null);
        if (willOpen) {
          panel.removeAttribute('hidden');
          trigger.setAttribute('aria-expanded', 'true');
        } else {
          panel.setAttribute('hidden', '');
          trigger.setAttribute('aria-expanded', 'false');
        }
        return;
      }
      if (!ev.target || !ev.target.closest || !ev.target.closest('[data-popover]')) {
        closeAllPopovers(null);
      }
    });

    // 5. Shared slide-over drawers ([data-drawer-open="id"], [data-drawer-close])
    var activeDrawer = null;

    function getOrCreateDrawerBackdrop() {
      var backdrop = document.querySelector('[data-ui-drawer-backdrop]');
      if (!backdrop) {
        backdrop = document.createElement('div');
        backdrop.className = 'ui-drawer-backdrop';
        backdrop.setAttribute('data-ui-drawer-backdrop', '1');
        backdrop.setAttribute('hidden', '');
        document.body.appendChild(backdrop);
        backdrop.addEventListener('click', function () {
          closeDrawer(activeDrawer);
        });
      }
      return backdrop;
    }

    function openDrawer(drawerEl, triggerEl) {
      if (!drawerEl) return;
      if (activeDrawer && activeDrawer !== drawerEl) {
        closeDrawer(activeDrawer);
      }
      var backdrop = getOrCreateDrawerBackdrop();
      drawerEl._triggerBtn = triggerEl || document.activeElement || null;
      activeDrawer = drawerEl;
      backdrop.removeAttribute('hidden');
      drawerEl.removeAttribute('hidden');
      document.body.classList.add('has-modal-open');
      var focusTarget = drawerEl.querySelector('[data-drawer-close], button, a[href], input, select, textarea');
      if (focusTarget && typeof focusTarget.focus === 'function') {
        setTimeout(function () { focusTarget.focus(); }, 30);
      }
    }

    function closeDrawer(drawerEl) {
      var target = drawerEl || activeDrawer;
      if (!target) return;
      target.setAttribute('hidden', '');
      var backdrop = document.querySelector('[data-ui-drawer-backdrop]');
      if (backdrop) backdrop.setAttribute('hidden', '');
      if (!document.querySelector('dialog.modal[open]')) {
        document.body.classList.remove('has-modal-open');
      }
      var trig = target._triggerBtn;
      target._triggerBtn = null;
      if (activeDrawer === target) activeDrawer = null;
      if (trig && typeof trig.focus === 'function') {
        trig.focus();
      }
    }

    document.addEventListener('click', function (ev) {
      var openBtn = ev.target && ev.target.closest ? ev.target.closest('[data-drawer-open]') : null;
      if (openBtn) {
        var id = openBtn.getAttribute('data-drawer-open');
        var el = id ? document.getElementById(id) : null;
        if (el) {
          ev.preventDefault();
          openDrawer(el, openBtn);
        }
        return;
      }
      var closeBtn = ev.target && ev.target.closest ? ev.target.closest('[data-drawer-close]') : null;
      if (closeBtn) {
        var parentDrawer = closeBtn.closest('.ui-drawer');
        if (parentDrawer) closeDrawer(parentDrawer);
      }
    });

    document.addEventListener('keydown', function (ev) {
      if (ev.key !== 'Escape') return;
      if (activeDrawer) {
        closeDrawer(activeDrawer);
        return;
      }
      var openPopover = document.querySelector('[data-popover]:not([hidden])');
      if (openPopover) {
        var trig = document.querySelector('[data-popover-trigger="' + openPopover.id + '"]');
        closeAllPopovers(null);
        if (trig && typeof trig.focus === 'function') trig.focus();
      }
    });

    // 6. Shared global toast API (hover/focus pauses auto-dismiss)
    function showToast(message, options) {
      var opts = options || {};
      var region = document.querySelector('[data-ui-toast-region]');
      if (!region) {
        region = document.createElement('div');
        region.className = 'ui-toast-region';
        region.setAttribute('data-ui-toast-region', '');
        region.setAttribute('aria-live', 'polite');
        document.body.appendChild(region);
      }

      var toast = document.createElement('div');
      toast.className = 'ui-toast' + (opts.type ? ' is-' + opts.type : '');
      toast.setAttribute('role', opts.type === 'error' ? 'alert' : 'status');

      var text = document.createElement('span');
      text.className = 'ui-toast-text';
      text.textContent = String(message || '');
      toast.appendChild(text);

      if (opts.actionLabel && opts.actionHref) {
        var act = document.createElement('a');
        act.className = 'cart-toast-link';
        act.href = String(opts.actionHref);
        act.textContent = String(opts.actionLabel);
        toast.appendChild(act);
      }

      var closeBtn = document.createElement('button');
      closeBtn.type = 'button';
      closeBtn.className = 'ui-toast-dismiss';
      closeBtn.setAttribute('aria-label', 'Dismiss notification');
      closeBtn.textContent = '\u00D7';
      toast.appendChild(closeBtn);

      var duration = typeof opts.duration === 'number' ? opts.duration : 4200;
      var timerId = null;

      function dismiss() {
        if (timerId !== null) {
          clearTimeout(timerId);
          timerId = null;
        }
        if (reducedMotion) {
          if (toast.parentNode) toast.remove();
          return;
        }
        toast.classList.add('is-leaving');
        setTimeout(function () {
          if (toast.parentNode) toast.remove();
        }, 200);
      }

      function schedule() {
        if (duration <= 0) return;
        if (timerId !== null) clearTimeout(timerId);
        timerId = setTimeout(dismiss, duration);
      }

      function pause() {
        if (timerId !== null) {
          clearTimeout(timerId);
          timerId = null;
        }
      }

      closeBtn.addEventListener('click', dismiss);
      toast.addEventListener('mouseenter', pause);
      toast.addEventListener('mouseleave', schedule);
      toast.addEventListener('focusin', pause);
      toast.addEventListener('focusout', schedule);

      region.appendChild(toast);
      schedule();
      return { dismiss: dismiss, el: toast };
    }

    function setButtonLoading(btn, isLoading, loadingLabel) {
      if (!btn) return;
      if (isLoading) {
        if (!btn.hasAttribute('data-ui-orig-label')) {
          btn.setAttribute('data-ui-orig-label', btn.textContent || '');
        }
        btn.disabled = true;
        btn.classList.add('is-loading');
        btn.setAttribute('aria-busy', 'true');
        if (typeof loadingLabel === 'string' && loadingLabel !== '') {
          btn.textContent = loadingLabel;
        }
      } else {
        btn.disabled = false;
        btn.classList.remove('is-loading');
        btn.removeAttribute('aria-busy');
        if (btn.hasAttribute('data-ui-orig-label')) {
          btn.textContent = btn.getAttribute('data-ui-orig-label') || '';
          btn.removeAttribute('data-ui-orig-label');
        }
      }
    }

    window.PawCarinoUI = {
      toast: showToast,
      openDrawer: openDrawer,
      closeDrawer: closeDrawer,
      setButtonLoading: setButtonLoading,
      initRegion: function (root) {
        if (!root) return;
        if (root.hasAttribute && root.hasAttribute('data-reveal')) {
          root.classList.add('is-revealed');
        }
        if (typeof root.querySelectorAll === 'function') {
          root.querySelectorAll('[data-reveal]').forEach(function (el) {
            el.classList.add('is-revealed');
          });
        }
        bindDialogModalsIn(root);
        bindConfirmAndDoubleSubmitIn(root);
        bindManagerCalendarIn(root);
      }
    };

    // Wire server-rendered flash toasts inside [data-ui-toast-region] (borderless × dismiss + auto-dismiss)
    document.querySelectorAll('[data-ui-toast-region] [data-server-toast]').forEach(function (toast) {
      var dismissBtn = toast.querySelector('[data-toast-dismiss]');
      var timerId = null;
      var duration = toast.classList.contains('is-error') ? 7000 : 5000;

      function dismiss() {
        if (timerId !== null) {
          clearTimeout(timerId);
          timerId = null;
        }
        if (reducedMotion) {
          if (toast.parentNode) toast.remove();
          return;
        }
        toast.classList.add('is-leaving');
        setTimeout(function () {
          if (toast.parentNode) toast.remove();
        }, 200);
      }

      function schedule() {
        if (timerId !== null) clearTimeout(timerId);
        timerId = setTimeout(dismiss, duration);
      }

      function pause() {
        if (timerId !== null) {
          clearTimeout(timerId);
          timerId = null;
        }
      }

      if (dismissBtn) dismissBtn.addEventListener('click', dismiss);
      toast.addEventListener('mouseenter', pause);
      toast.addEventListener('mouseleave', schedule);
      toast.addEventListener('focusin', pause);
      toast.addEventListener('focusout', schedule);
      schedule();
    });
  })();

  /* ========================================================================
     VETERINARIAN WORKSPACE INTERACTIONS
     - Animated searchable comboboxes (async patient lookup + skeleton state)
     - Accessible modals (focus restore, Escape close, dynamic record actions)
     - Finalized-record authorized revision mode toggle
     - Invalid submission feedback & button loading states
     ======================================================================== */
  (function initVeterinarianWorkspace() {
    var root = document.querySelector('[data-vet-workspace]');
    if (!root) return;

    function notify(msg, type) {
      if (window.PawCarinoUI && typeof window.PawCarinoUI.toast === 'function') {
        window.PawCarinoUI.toast(msg, { type: type || 'error' });
      }
    }

    // 1. Modals
    var activeModal = null;
    var lastTrigger = null;

    function openModal(modal, trigger) {
      if (!modal) return;
      lastTrigger = trigger || document.activeElement;
      modal.hidden = false;
      activeModal = modal;
      document.body.style.overflow = 'hidden';
      var focusable = modal.querySelector('input:not([type="hidden"]):not(:disabled), select:not(:disabled), textarea:not(:disabled), button:not([data-close-modal])');
      if (focusable) {
        setTimeout(function () { focusable.focus(); }, 20);
      }
    }

    function closeModal(modal) {
      var target = modal || activeModal;
      if (!target) return;
      target.hidden = true;
      if (activeModal === target) activeModal = null;
      document.body.style.overflow = '';
      if (lastTrigger && typeof lastTrigger.focus === 'function') {
        lastTrigger.focus();
      }
      lastTrigger = null;
    }

    root.addEventListener('click', function (e) {
      var openBtn = e.target.closest('[data-open-modal]');
      if (openBtn) {
        var id = openBtn.getAttribute('data-open-modal');
        openModal(document.getElementById(id), openBtn);
        return;
      }

      var diagBtn = e.target.closest('[data-open-diag-modal]');
      if (diagBtn) {
        var diagModal = document.getElementById('modal-diag-result');
        if (!diagModal) return;
        var diagId = diagBtn.getAttribute('data-diag-id') || '0';
        var form = diagModal.querySelector('[data-diag-result-form]');
        if (form) form.action = '/vetclinic/vet/diagnostics/' + diagId + '/result';
        var titleEl = diagModal.querySelector('[data-diag-modal-title]');
        if (titleEl) titleEl.textContent = diagBtn.getAttribute('data-diag-name') || 'Enter Diagnostic Result';
        var stSel = diagModal.querySelector('[data-diag-field="status"]');
        if (stSel) {
          var curSt = diagBtn.getAttribute('data-diag-status') || 'PENDING';
          stSel.value = (curSt === 'PENDING' || curSt === 'IN_PROGRESS') ? 'COMPLETED' : curSt;
        }
        var sumEl = diagModal.querySelector('[data-diag-field="result_summary"]');
        if (sumEl) sumEl.value = diagBtn.getAttribute('data-diag-summary') || '';
        var refEl = diagModal.querySelector('[data-diag-field="reference_range"]');
        if (refEl) refEl.value = diagBtn.getAttribute('data-diag-ref') || '';
        var interpEl = diagModal.querySelector('[data-diag-field="clinical_interpretation"]');
        if (interpEl) interpEl.value = diagBtn.getAttribute('data-diag-interp') || '';
        var abnEl = diagModal.querySelector('[data-diag-field="is_abnormal"]');
        if (abnEl) abnEl.checked = diagBtn.getAttribute('data-diag-abnormal') === '1';
        openModal(diagModal, diagBtn);
        return;
      }

      var rxBtn = e.target.closest('[data-open-rx-status-modal]');
      if (rxBtn) {
        var rxModal = document.getElementById('modal-rx-status');
        if (!rxModal) return;
        var rxId = rxBtn.getAttribute('data-rx-id') || '0';
        var rxForm = rxModal.querySelector('[data-rx-status-form]');
        if (rxForm) rxForm.action = '/vetclinic/vet/prescriptions/' + rxId + '/status';
        var rxLbl = rxModal.querySelector('[data-rx-modal-label]');
        if (rxLbl) rxLbl.textContent = rxBtn.getAttribute('data-rx-label') || '';
        var rxRet = rxModal.querySelector('[data-rx-return]');
        if (rxRet && rxBtn.getAttribute('data-return-to')) {
          rxRet.value = rxBtn.getAttribute('data-return-to');
        }
        openModal(rxModal, rxBtn);
        return;
      }

      var closeBtn = e.target.closest('[data-close-modal]');
      if (closeBtn) {
        closeModal(closeBtn.closest('.vet-modal-backdrop'));
        return;
      }

      if (e.target.classList && e.target.classList.contains('vet-modal-backdrop')) {
        closeModal(e.target);
      }
    });

    document.addEventListener('keydown', function (e) {
      if (e.key === 'Escape' && activeModal) {
        e.preventDefault();
        closeModal(activeModal);
      }
    });

    // 2. Finalized-Record Authorized Revision Mode
    var chartForm = document.getElementById('vet-clinical-chart-form');
    var revToggle = root.querySelector('[data-toggle-revision-mode]');
    var revPanel = root.querySelector('[data-revision-panel]');
    var revSubmitBar = root.querySelector('[data-revision-submit-bar]');
    if (chartForm && revToggle && revPanel) {
      var clinicalInputs = Array.prototype.slice.call(chartForm.querySelectorAll('[data-clinical-input]'));
      var originalValues = clinicalInputs.map(function (el) { return el.value; });

      function setRevisionMode(active) {
        revPanel.hidden = !active;
        if (revSubmitBar) revSubmitBar.hidden = !active;
        revToggle.setAttribute('aria-expanded', active ? 'true' : 'false');
        var reasonField = document.getElementById('revision_reason');
        if (reasonField) reasonField.required = active;
        clinicalInputs.forEach(function (el, idx) {
          el.disabled = !active;
          if (!active) el.value = originalValues[idx];
        });
        if (active) {
          revPanel.scrollIntoView({ behavior: 'smooth', block: 'center' });
          if (reasonField) setTimeout(function () { reasonField.focus(); }, 180);
        }
      }

      revToggle.addEventListener('click', function () {
        setRevisionMode(revPanel.hidden);
      });
      root.querySelectorAll('[data-cancel-revision-mode]').forEach(function (btn) {
        btn.addEventListener('click', function () { setRevisionMode(false); });
      });
    }

    // 3. Animated Searchable Comboboxes (with async patient lookup + skeleton state)
    root.querySelectorAll('[data-vet-combobox]').forEach(function (box) {
      var hiddenVal = box.querySelector('[data-combo-value]');
      var input = box.querySelector('[data-combo-input]');
      var panel = box.querySelector('[data-combo-panel]');
      var optionsWrap = box.querySelector('[data-combo-options]');
      var emptyMsg = box.querySelector('[data-combo-empty]');
      var skeleton = box.querySelector('[data-combo-skeleton]');
      var searchUrl = box.getAttribute('data-search-url') || '';
      if (!hiddenVal || !input || !panel || !optionsWrap) return;

      var highlightIdx = -1;
      var fetchTimer = null;
      var abortCtrl = null;

      function getVisibleOptions() {
        return Array.prototype.slice.call(optionsWrap.querySelectorAll('[data-combo-option]')).filter(function (o) {
          return !o.hidden;
        });
      }

      function openPanel() {
        panel.hidden = false;
        input.setAttribute('aria-expanded', 'true');
      }

      function closePanel() {
        panel.hidden = true;
        input.setAttribute('aria-expanded', 'false');
        highlightIdx = -1;
      }

      function updateHighlight() {
        var opts = getVisibleOptions();
        opts.forEach(function (o, i) {
          o.classList.toggle('is-highlighted', i === highlightIdx);
          if (i === highlightIdx) o.scrollIntoView({ block: 'nearest' });
        });
      }

      function selectOption(opt) {
        if (!opt) return;
        var val = opt.getAttribute('data-value') || '';
        var lbl = opt.getAttribute('data-label') || opt.textContent.trim();
        hiddenVal.value = val;
        input.value = lbl;
        optionsWrap.querySelectorAll('[data-combo-option]').forEach(function (o) {
          o.classList.toggle('is-selected', o.getAttribute('data-value') === val);
        });
        var field = box.closest('.vet-field');
        if (field) field.classList.remove('has-error');

        // Autofill baseline pet weight if empty
        var w = opt.getAttribute('data-weight');
        var weightInput = document.querySelector('[data-weight-autofill]');
        if (w && weightInput && weightInput.value === '') {
          weightInput.value = w;
        }

        // Sync dynamic form action (e.g. Quick Order Diagnostic / Issue Prescription)
        var dynForm = box.closest('[data-dynamic-record-form]');
        if (dynForm && val) {
          var tmpl = dynForm.getAttribute('data-dynamic-record-form') || '';
          dynForm.action = tmpl.replace('{id}', encodeURIComponent(val));
        }

        closePanel();
      }

      function filterLocal(q) {
        var needle = q.trim().toLowerCase();
        var shown = 0;
        optionsWrap.querySelectorAll('[data-combo-option]').forEach(function (opt) {
          var txt = ((opt.getAttribute('data-label') || '') + ' ' + opt.textContent).toLowerCase();
          var match = needle === '' || txt.indexOf(needle) !== -1;
          opt.hidden = !match;
          if (match) shown++;
        });
        if (emptyMsg) emptyMsg.hidden = shown > 0;
        highlightIdx = shown > 0 ? 0 : -1;
        updateHighlight();
      }

      function renderAsyncPatients(patients) {
        optionsWrap.innerHTML = '';
        patients.forEach(function (pt) {
          var btn = document.createElement('button');
          btn.type = 'button';
          btn.className = 'vet-combo-option';
          btn.setAttribute('role', 'option');
          btn.setAttribute('data-combo-option', '');
          btn.setAttribute('data-value', String(pt.pet_id));
          var label = pt.pet_name + ' · ' + pt.species + (pt.breed ? ' (' + pt.breed + ')' : '') + ' — ' + pt.owner_name;
          btn.setAttribute('data-label', label);
          if (pt.weight_kg !== null && pt.weight_kg !== undefined) {
            btn.setAttribute('data-weight', Number(pt.weight_kg).toFixed(2));
          }
          var main = document.createElement('span');
          main.className = 'vet-combo-opt-main';
          main.textContent = pt.pet_name + ' ';
          var sm = document.createElement('small');
          sm.textContent = pt.species + (pt.breed ? ' · ' + pt.breed : '');
          main.appendChild(sm);
          var sub = document.createElement('span');
          sub.className = 'vet-combo-opt-sub';
          sub.textContent = 'Owner: ' + pt.owner_name;
          btn.appendChild(main);
          btn.appendChild(sub);
          optionsWrap.appendChild(btn);
        });
        if (emptyMsg) emptyMsg.hidden = patients.length > 0;
        highlightIdx = patients.length > 0 ? 0 : -1;
        updateHighlight();
      }

      input.addEventListener('focus', function () {
        openPanel();
        if (!searchUrl) filterLocal(input.value);
      });

      input.addEventListener('input', function () {
        hiddenVal.value = '';
        openPanel();
        var q = input.value;
        if (!searchUrl) {
          filterLocal(q);
          return;
        }
        if (fetchTimer) clearTimeout(fetchTimer);
        if (skeleton) skeleton.hidden = false;
        if (emptyMsg) emptyMsg.hidden = true;
        optionsWrap.hidden = true;

        fetchTimer = setTimeout(function () {
          if (abortCtrl) abortCtrl.abort();
          abortCtrl = typeof AbortController !== 'undefined' ? new AbortController() : null;
          fetch(searchUrl + '?q=' + encodeURIComponent(q), {
            headers: { 'Accept': 'application/json' },
            signal: abortCtrl ? abortCtrl.signal : undefined
          })
            .then(function (r) { return r.json(); })
            .then(function (data) {
              if (skeleton) skeleton.hidden = true;
              optionsWrap.hidden = false;
              renderAsyncPatients(Array.isArray(data.patients) ? data.patients : []);
            })
            .catch(function (err) {
              if (err && err.name === 'AbortError') return;
              if (skeleton) skeleton.hidden = true;
              optionsWrap.hidden = false;
              filterLocal(q);
            });
        }, 180);
      });

      input.addEventListener('keydown', function (e) {
        var opts = getVisibleOptions();
        if (e.key === 'ArrowDown') {
          e.preventDefault();
          if (panel.hidden) openPanel();
          if (opts.length) {
            highlightIdx = (highlightIdx + 1) % opts.length;
            updateHighlight();
          }
        } else if (e.key === 'ArrowUp') {
          e.preventDefault();
          if (opts.length) {
            highlightIdx = (highlightIdx - 1 + opts.length) % opts.length;
            updateHighlight();
          }
        } else if (e.key === 'Enter' && !panel.hidden) {
          if (highlightIdx >= 0 && opts[highlightIdx]) {
            e.preventDefault();
            selectOption(opts[highlightIdx]);
          }
        } else if (e.key === 'Escape' && !panel.hidden) {
          e.preventDefault();
          closePanel();
        }
      });

      optionsWrap.addEventListener('click', function (e) {
        var opt = e.target.closest('[data-combo-option]');
        if (opt) selectOption(opt);
      });

      document.addEventListener('click', function (e) {
        if (!box.contains(e.target)) closePanel();
      });
    });

    // 4. Form Validation Feedback & Animated Submit Button State
    root.querySelectorAll('[data-vet-form]').forEach(function (form) {
      var clickedSubmit = null;
      form.addEventListener('click', function (e) {
        var btn = e.target.closest('button[type="submit"], button:not([type])');
        if (btn && form.contains(btn)) clickedSubmit = btn;
      });

      form.addEventListener('submit', function (e) {
        var firstInvalid = null;

        // Validate combobox hidden required fields
        form.querySelectorAll('[data-vet-combobox] [data-combo-value][required]').forEach(function (hid) {
          var field = hid.closest('.vet-field');
          if (!hid.value) {
            if (field) field.classList.add('has-error');
            if (!firstInvalid) firstInvalid = field ? field.querySelector('[data-combo-input]') : hid;
          }
        });

        // Validate visible required inputs
        form.querySelectorAll('input[required]:not([type="hidden"]):not(:disabled), textarea[required]:not(:disabled), select[required]:not(:disabled)').forEach(function (el) {
          var field = el.closest('.vet-field');
          if (!el.checkValidity() || (typeof el.value === 'string' && el.value.trim() === '')) {
            if (field) field.classList.add('has-error');
            if (!firstInvalid) firstInvalid = el;
          } else if (field) {
            field.classList.remove('has-error');
          }
        });

        if (firstInvalid) {
          e.preventDefault();
          var errField = firstInvalid.closest('.vet-field') || firstInvalid;
          errField.classList.remove('vet-shake');
          void errField.offsetWidth;
          errField.classList.add('vet-shake');
          if (typeof firstInvalid.focus === 'function') firstInvalid.focus();
          notify('Please complete the highlighted required clinical fields.', 'error');
          return;
        }

        // Optional confirmation if finalizing with pending diagnostics
        if (clickedSubmit && clickedSubmit.getAttribute('data-confirm-finalize')) {
          var msg = clickedSubmit.getAttribute('data-confirm-finalize');
          if (msg && !window.confirm(msg)) {
            e.preventDefault();
            return;
          }
        }

        // Loading button state
        var activeBtn = clickedSubmit || form.querySelector('[data-vet-submit]');
        if (activeBtn) {
          activeBtn.classList.add('is-loading');
          activeBtn.setAttribute('aria-busy', 'true');
        }
      });
    });
  })();

  // ---- Universal No-Reload Pagination Across All Views ----------------
  (function () {
    var PAGINATION_LINK_SELECTOR = [
      'nav.pagination-centered a[href]',
      'nav.pagination a[href]',
      '.pagination-bar a[href]',
      'nav[aria-label*="paginat" i] a[href]',
      'nav[aria-label*="pages" i] a[href]',
      'a.pagination-prev[href]',
      'a.pagination-next[href]',
      'a[href*="service_page="]'
    ].join(', ');

    var activeFetch = false;

    function findPaginationContainer(el) {
      return el.closest('section.card, div.card, section[id], main') || document.querySelector('main');
    }

    function matchContainerInDoc(doc, container, navAriaLabel) {
      if (container && container.id) {
        var byId = doc.getElementById(container.id);
        if (byId) return byId;
      }
      if (navAriaLabel) {
        var navs = doc.querySelectorAll('nav[aria-label]');
        for (var i = 0; i < navs.length; i++) {
          if (navs[i].getAttribute('aria-label') === navAriaLabel) {
            var matched = findPaginationContainer(navs[i]);
            if (matched) return matched;
          }
        }
      }
      if (container && container.tagName) {
        var main = document.querySelector('main');
        var nextMain = doc.querySelector('main');
        if (main && nextMain) {
          var sel = container.classList.contains('card') ? '.card' : container.tagName.toLowerCase();
          var curList = Array.prototype.slice.call(main.querySelectorAll(sel));
          var idx = curList.indexOf(container);
          if (idx !== -1) {
            var nextList = nextMain.querySelectorAll(sel);
            if (nextList[idx]) return nextList[idx];
          }
        }
      }
      return doc.querySelector('main');
    }

    function revealSwappedNodes(root) {
      if (!root) return;
      if (root.hasAttribute && root.hasAttribute('data-reveal')) {
        root.classList.add('is-revealed');
      }
      root.querySelectorAll('[data-reveal]').forEach(function (el) {
        el.classList.add('is-revealed');
      });
    }

    function bindModalsIn(root) {
      if (!root) return;
      root.querySelectorAll('[data-modal-open]').forEach(function (btn) {
        if (btn.dataset.pawModalBound) return;
        btn.dataset.pawModalBound = '1';
        btn.addEventListener('click', function () {
          var dlgId = btn.getAttribute('data-modal-open');
          var dlg = document.getElementById(dlgId);
          if (dlg && typeof dlg.showModal === 'function') {
            dlg._triggerBtn = btn;
            dlg.showModal();
          }
        });
      });
    }

    async function navigatePaginated(url, container, navAriaLabel, pushHistory) {
      if (activeFetch || !container) return;
      activeFetch = true;
      container.setAttribute('aria-busy', 'true');
      container.style.opacity = '0.6';

      try {
        var res = await fetch(url, {
          headers: { 'X-Requested-With': 'XMLHttpRequest' },
          credentials: 'same-origin'
        });
        if (!res.ok) throw new Error('HTTP ' + res.status);
        var ct = (res.headers.get('Content-Type') || '').toLowerCase();
        if (ct.indexOf('text/html') === -1) throw new Error('Non-HTML response');

        var html = await res.text();
        var doc = new DOMParser().parseFromString(html, 'text/html');
        var nextContainer = matchContainerInDoc(doc, container, navAriaLabel);
        if (!nextContainer) throw new Error('Target container not found');

        container.innerHTML = nextContainer.innerHTML;
        revealSwappedNodes(container);
        bindModalsIn(container);
        container.dispatchEvent(new CustomEvent('pawcarino:paginated', { bubbles: true, detail: { url: url } }));

        if (pushHistory && window.history && typeof window.history.pushState === 'function') {
          window.history.pushState({
            pawcarinoPaginated: true,
            url: url,
            containerId: container.id || '',
            navAriaLabel: navAriaLabel || ''
          }, '', url);
        }
      } catch (err) {
        window.location.href = url;
      } finally {
        activeFetch = false;
        container.removeAttribute('aria-busy');
        container.style.opacity = '';
      }
    }

    document.addEventListener('click', function (e) {
      if (e.defaultPrevented || e.button !== 0 || e.metaKey || e.ctrlKey || e.shiftKey || e.altKey) return;
      var link = e.target && e.target.closest ? e.target.closest(PAGINATION_LINK_SELECTOR) : null;
      if (!link || !link.href) return;
      if (link.hasAttribute('data-async-link') || link.closest('[data-async-region]')) return;
      if (link.hasAttribute('download') || (link.target && link.target !== '_self')) return;
      if (link.closest('dialog')) return;

      var parsed;
      try {
        parsed = new URL(link.href, window.location.origin);
      } catch (err) {
        return;
      }
      if (parsed.origin !== window.location.origin || parsed.pathname !== window.location.pathname) return;

      var container = findPaginationContainer(link);
      if (!container) return;

      var nav = link.closest('nav[aria-label]');
      var navAriaLabel = nav ? (nav.getAttribute('aria-label') || '') : '';
      e.preventDefault();
      navigatePaginated(parsed.toString(), container, navAriaLabel, true);
    });

    window.addEventListener('popstate', function (e) {
      var state = e.state;
      if (!state || !state.pawcarinoPaginated) return;
      var container = state.containerId ? document.getElementById(state.containerId) : null;
      if (!container && state.navAriaLabel) {
        var navs = document.querySelectorAll('nav[aria-label]');
        for (var i = 0; i < navs.length; i++) {
          if (navs[i].getAttribute('aria-label') === state.navAriaLabel) {
            container = findPaginationContainer(navs[i]);
            break;
          }
        }
      }
      container = container || document.querySelector('main');
      if (container) {
        navigatePaginated(window.location.href, container, state.navAriaLabel || '', false);
      }
    });
  })();

  // =========================================================================
  // Shared Stage 2B Asynchronous Region & Mutation Controller (PawCarinoUI.async)
  // =========================================================================
  (function initAsyncRegionController() {
    var regionNodes = Array.prototype.slice.call(document.querySelectorAll('[data-async-region]'));
    var asyncForms = Array.prototype.slice.call(document.querySelectorAll('form[data-async-form]'));
    var asyncMutateForms = Array.prototype.slice.call(document.querySelectorAll('form[data-async-mutate]'));
    if (regionNodes.length === 0 && asyncForms.length === 0 && asyncMutateForms.length === 0) {
      return;
    }

    var initialPathname = window.location.pathname;
    var regionStates = Object.create(null);

    function getRegionState(regionId) {
      if (!regionStates[regionId]) {
        regionStates[regionId] = {
          latestSeq: 0,
          abortCtrl: null,
          debounceTimer: null,
          loadingTimer: null,
          lastLoadedUrl: window.location.href
        };
      }
      return regionStates[regionId];
    }

    function getRegionEl(regionId) {
      if (!regionId) return null;
      return document.querySelector('[data-async-region="' + regionId + '"]');
    }

    function applyStats(statsObj) {
      if (!statsObj || typeof statsObj !== 'object') return;
      Object.keys(statsObj).forEach(function (key) {
        document.querySelectorAll('[data-async-stat="' + key + '"]').forEach(function (el) {
          var tmpl = el.getAttribute('data-async-stat-template');
          var val = String(statsObj[key]);
          el.textContent = tmpl ? tmpl.replace('{value}', val) : val;
        });
      });
    }

    function closeOpenDialogsIn(container, extraDialog) {
      var dialogs = [];
      if (container && typeof container.querySelectorAll === 'function') {
        container.querySelectorAll('dialog[open]').forEach(function (d) {
          dialogs.push(d);
        });
      }
      if (extraDialog && extraDialog.tagName === 'DIALOG' && extraDialog.open && dialogs.indexOf(extraDialog) === -1) {
        dialogs.push(extraDialog);
      }
      dialogs.forEach(function (d) {
        d._triggerBtn = null;
        try {
          d.close();
        } catch (err) {
          d.removeAttribute('open');
        }
      });
      syncBodyModalLock();
    }

    function syncResetVisibility(form) {
      if (!form) return;
      var resetEl = form.querySelector('[data-async-reset]');
      if (!resetEl) return;
      var hasActiveFilter = false;
      form.querySelectorAll('input:not([type="hidden"]), select').forEach(function (ctrl) {
        if (!ctrl.name || ctrl.hasAttribute('data-async-no-reset')) return;
        var defVal = ctrl.getAttribute('data-default-value') || '';
        var curVal = (ctrl.value || '').trim();
        if (curVal !== defVal) {
          hasActiveFilter = true;
        }
      });
      if (hasActiveFilter) {
        resetEl.removeAttribute('hidden');
      } else {
        resetEl.setAttribute('hidden', '');
      }
    }

    function buildFormUrl(form) {
      var action = form.getAttribute('action') || window.location.pathname;
      var url = new URL(action, window.location.origin);
      var fd = new FormData(form);
      fd.forEach(function (val, key) {
        var str = typeof val === 'string' ? val.trim() : '';
        var ctrl = form.elements[key];
        var defVal = (ctrl && ctrl.getAttribute) ? (ctrl.getAttribute('data-default-value') || '') : '';
        if (str !== '' && str !== defVal) {
          url.searchParams.set(key, str);
        } else if (ctrl && ctrl.type === 'hidden' && str !== '') {
          url.searchParams.set(key, str);
        }
      });
      return url.toString();
    }

    function syncFormsFromLocation() {
      var params = new URLSearchParams(window.location.search);
      document.querySelectorAll('form[data-async-form]').forEach(function (form) {
        form.querySelectorAll('input:not([type="hidden"]), select').forEach(function (ctrl) {
          if (!ctrl.name) return;
          var defVal = ctrl.getAttribute('data-default-value') || '';
          ctrl.value = params.has(ctrl.name) ? (params.get(ctrl.name) || '') : defVal;
        });
        syncResetVisibility(form);
      });
    }

    function clearFormErrors(form) {
      if (!form) return;
      var banner = form.querySelector('[data-async-form-errors]');
      if (banner) {
        banner.textContent = '';
        banner.setAttribute('hidden', '');
      }
      form.querySelectorAll('[data-field-error]').forEach(function (el) {
        el.textContent = '';
        el.setAttribute('hidden', '');
      });
      form.querySelectorAll('[aria-invalid="true"]').forEach(function (inp) {
        inp.removeAttribute('aria-invalid');
      });
    }

    function showFormErrors(form, message, errorsMap) {
      if (!form) return;
      clearFormErrors(form);
      var firstInvalid = null;
      var listItems = [];

      if (errorsMap && typeof errorsMap === 'object') {
        Object.keys(errorsMap).forEach(function (field) {
          var errText = String(errorsMap[field] || '');
          if (!errText) return;
          listItems.push(errText);
          var fieldErrEl = form.querySelector('[data-field-error="' + field + '"]');
          if (fieldErrEl) {
            fieldErrEl.textContent = errText;
            fieldErrEl.removeAttribute('hidden');
          }
          var inp = form.querySelector('[name="' + field + '"]');
          if (inp) {
            inp.setAttribute('aria-invalid', 'true');
            if (!firstInvalid) firstInvalid = inp;
          }
        });
      }

      var banner = form.querySelector('[data-async-form-errors]');
      if (banner) {
        banner.textContent = '';
        if (listItems.length > 1) {
          var strong = document.createElement('strong');
          strong.textContent = 'Please correct the following:';
          banner.appendChild(strong);
          var ul = document.createElement('ul');
          ul.style.margin = '0.25rem 0 0 1.25rem';
          ul.style.padding = '0';
          listItems.forEach(function (txt) {
            var li = document.createElement('li');
            li.textContent = txt;
            ul.appendChild(li);
          });
          banner.appendChild(ul);
        } else {
          banner.textContent = listItems[0] || message || 'Please check your input and try again.';
        }
        banner.removeAttribute('hidden');
      } else if (window.PawCarinoUI && typeof window.PawCarinoUI.toast === 'function') {
        window.PawCarinoUI.toast(listItems[0] || message || 'Please check your input and try again.', { type: 'error' });
      }

      if (firstInvalid && typeof firstInvalid.focus === 'function') {
        firstInvalid.focus();
      }
    }

    function applyBadges(badgesObj) {
      if (!badgesObj || typeof badgesObj !== 'object') return;
      Object.keys(badgesObj).forEach(function (elId) {
        var el = document.getElementById(elId);
        var cfg = badgesObj[elId];
        if (!el || !cfg || typeof cfg !== 'object') return;
        if (typeof cfg.text === 'string') {
          el.textContent = cfg.text;
        }
        if (typeof cfg.className === 'string') {
          el.className = cfg.className;
        }
      });
    }

    async function loadRegion(regionId, url, historyMode) {
      var regionEl = getRegionEl(regionId);
      if (!regionEl) {
        window.location.assign(url);
        return;
      }

      var state = getRegionState(regionId);
      if (state.abortCtrl && typeof state.abortCtrl.abort === 'function') {
        state.abortCtrl.abort();
      }
      if (state.loadingTimer) {
        clearTimeout(state.loadingTimer);
        state.loadingTimer = null;
      }
      var ctrl = typeof AbortController === 'function' ? new AbortController() : null;
      state.abortCtrl = ctrl;
      var seq = ++state.latestSeq;

      document.body.classList.remove('is-page-switching');
      regionEl.setAttribute('aria-busy', 'true');
      // Delay dimming by 160ms so fast responses swap seamlessly without visible flicker
      state.loadingTimer = setTimeout(function () {
        if (seq === state.latestSeq) {
          regionEl.classList.add('is-async-loading');
        }
      }, 160);

      try {
        var res = await fetch(url, {
          method: 'GET',
          headers: {
            'X-PawCarino-Async': 'partial',
            'X-PawCarino-Target': regionId,
            'Accept': 'text/html'
          },
          credentials: 'same-origin',
          signal: ctrl ? ctrl.signal : undefined
        });

        if (seq !== state.latestSeq) return;

        if (res.status === 401) {
          var authData = await res.json().catch(function () { return null; });
          var redir = res.headers.get('X-PawCarino-Redirect') || (authData && authData.redirect_url) || '/login';
          window.location.assign(redir);
          return;
        }

        if (!res.ok) {
          var errJson = await res.json().catch(function () { return null; });
          if (errJson && errJson.error && window.PawCarinoUI && typeof window.PawCarinoUI.toast === 'function') {
            window.PawCarinoUI.toast(errJson.error, { type: 'error' });
            return;
          }
          throw new Error('HTTP ' + res.status);
        }

        var partialHeader = res.headers.get('X-PawCarino-Partial');
        if (partialHeader !== regionId) {
          throw new Error('Unexpected partial response header');
        }

        var statsHeader = res.headers.get('X-PawCarino-Stats');
        var html = await res.text();
        if (seq !== state.latestSeq) return;

        closeOpenDialogsIn(regionEl, null);
        regionEl.innerHTML = html;

        if (statsHeader) {
          try {
            applyStats(JSON.parse(statsHeader));
          } catch (e) {}
        }

        if (window.PawCarinoUI && typeof window.PawCarinoUI.initRegion === 'function') {
          window.PawCarinoUI.initRegion(regionEl);
        }

        regionEl.dispatchEvent(new CustomEvent('pawcarino:paginated', {
          bubbles: true,
          detail: { url: url, region: regionId }
        }));

        state.lastLoadedUrl = url;
        // Sync any [data-async-tab] controls and hidden [data-async-tab-input] for this region
        try {
          var loadedUrlObj = new URL(url, window.location.origin);
          var activeTabVal = loadedUrlObj.searchParams.get('tab');
          var tabLinks = document.querySelectorAll('[data-async-tab][data-async-target="' + regionId + '"]');
          if (tabLinks.length > 0) {
            var resolvedTab = activeTabVal || (tabLinks[0].getAttribute('data-async-tab') || '');
            tabLinks.forEach(function (tl) {
              var isAct = tl.getAttribute('data-async-tab') === resolvedTab;
              tl.classList.toggle('is-active', isAct);
              tl.setAttribute('aria-selected', isAct ? 'true' : 'false');
            });
            document.querySelectorAll('form[data-async-form][data-async-target="' + regionId + '"] input[data-async-tab-input]').forEach(function (inp) {
              inp.value = resolvedTab;
            });
            var urlQ = loadedUrlObj.searchParams.get('q') || '';
            document.querySelectorAll('form[data-async-form][data-async-target="' + regionId + '"] input[type="search"]').forEach(function (sInp) {
              if (document.activeElement !== sInp) {
                sInp.value = urlQ;
              }
            });
          }
        } catch (e) {}
        if (window.history) {
          var historyPayload = {
            pawAsync: true,
            pathname: window.location.pathname,
            url: url,
            region: regionId
          };
          if (historyMode === 'push' && typeof window.history.pushState === 'function') {
            window.history.pushState(historyPayload, '', url);
          } else if (historyMode === 'replace' && typeof window.history.replaceState === 'function') {
            window.history.replaceState(historyPayload, '', url);
          }
        }
      } catch (err) {
        if (err && err.name === 'AbortError') return;
        window.location.assign(url);
      } finally {
        if (seq === state.latestSeq) {
          if (state.loadingTimer) {
            clearTimeout(state.loadingTimer);
            state.loadingTimer = null;
          }
          state.abortCtrl = null;
          regionEl.removeAttribute('aria-busy');
          regionEl.classList.remove('is-async-loading');
        }
      }
    }

    async function submitMutation(form) {
      if (!form || form._submitting) return;
      var regionId = form.getAttribute('data-async-target') || '';
      var regionEl = getRegionEl(regionId);
      var submitBtn = form.querySelector('button[type="submit"], button:not([type]), input[type="submit"]');
      var pendingLabel = (form.getAttribute('data-async-pending') || '').trim();
      var state = regionId ? getRegionState(regionId) : null;

      clearFormErrors(form);
      form._submitting = true;
      if (submitBtn && window.PawCarinoUI && typeof window.PawCarinoUI.setButtonLoading === 'function') {
        window.PawCarinoUI.setButtonLoading(submitBtn, true, pendingLabel || undefined);
      } else if (submitBtn) {
        submitBtn.disabled = true;
      }

      if (state) {
        if (state.debounceTimer) {
          clearTimeout(state.debounceTimer);
          state.debounceTimer = null;
        }
        if (state.abortCtrl && typeof state.abortCtrl.abort === 'function') {
          state.abortCtrl.abort();
          state.abortCtrl = null;
        }
        state.latestSeq++;
      }

      var currentUrl = window.location.pathname + window.location.search;
      var body = new URLSearchParams(new FormData(form));

      try {
        var res = await fetch(form.getAttribute('action') || window.location.href, {
          method: 'POST',
          headers: {
            'Content-Type': 'application/x-www-form-urlencoded',
            'Accept': 'application/json',
            'X-PawCarino-Async': 'json',
            'X-PawCarino-Current-Url': currentUrl
          },
          credentials: 'same-origin',
          body: body.toString()
        });

        var data = await res.json().catch(function () { return null; });

        if (res.status === 401) {
          var redir = res.headers.get('X-PawCarino-Redirect') || (data && data.redirect_url) || '/login';
          window.location.assign(redir);
          return;
        }

        if (!res.ok || !data || !data.ok) {
          var errMsg = (data && data.error) ? String(data.error) : 'Unable to complete that request. Please try again.';
          if (res.status === 422 || res.status === 409) {
            showFormErrors(form, errMsg, data ? data.errors : null);
          } else if (window.PawCarinoUI && typeof window.PawCarinoUI.toast === 'function') {
            window.PawCarinoUI.toast(errMsg, { type: 'error' });
          }
          return;
        }

        if (state) {
          state.latestSeq++;
        }

        var parentDialog = form.closest('dialog.modal');
        closeOpenDialogsIn(regionEl, parentDialog);

        if (regionEl && typeof data.region_html === 'string') {
          regionEl.innerHTML = data.region_html;
          if (window.PawCarinoUI && typeof window.PawCarinoUI.initRegion === 'function') {
            window.PawCarinoUI.initRegion(regionEl);
          }
          regionEl.dispatchEvent(new CustomEvent('pawcarino:paginated', {
            bubbles: true,
            detail: { url: window.location.href, region: regionId }
          }));
        }

        if (data.stats && typeof data.stats === 'object') {
          applyStats(data.stats);
        }
        if (data.badges && typeof data.badges === 'object') {
          applyBadges(data.badges);
        }

        if (form.getAttribute('data-async-reset-on-success') === '1' && form.isConnected) {
          form.reset();
          clearFormErrors(form);
        }

        if (regionEl) {
          var focusTarget = null;
          if (data.focus_selector) {
            focusTarget = regionEl.querySelector(data.focus_selector);
          }
          if (!focusTarget) {
            focusTarget = regionEl.querySelector('h2, table button, a[href]');
          }
          if (focusTarget && typeof focusTarget.focus === 'function') {
            if (!focusTarget.hasAttribute('tabindex') && focusTarget.tagName === 'H2') {
              focusTarget.setAttribute('tabindex', '-1');
            }
            focusTarget.focus();
          }
        }

        if (data.message && window.PawCarinoUI && typeof window.PawCarinoUI.toast === 'function') {
          window.PawCarinoUI.toast(String(data.message), { type: data.toast_type || 'success' });
        }
      } catch (err) {
        if (window.PawCarinoUI && typeof window.PawCarinoUI.toast === 'function') {
          window.PawCarinoUI.toast('Network error while saving changes. Please verify before retrying.', { type: 'error' });
        }
      } finally {
        form._submitting = false;
        if (submitBtn && submitBtn.isConnected) {
          if (window.PawCarinoUI && typeof window.PawCarinoUI.setButtonLoading === 'function') {
            window.PawCarinoUI.setButtonLoading(submitBtn, false);
          } else {
            submitBtn.disabled = false;
          }
        }
      }
    }

    // Stamp initial history entry so Back to initial state restores properly
    if (window.history && typeof window.history.replaceState === 'function' && window.history.state === null) {
      var initialRegionIds = regionNodes.map(function (el) { return el.getAttribute('data-async-region') || ''; }).filter(Boolean);
      window.history.replaceState({
        pawAsync: true,
        pathname: initialPathname,
        url: window.location.href,
        regions: initialRegionIds
      }, '', window.location.href);
    }

    // Progressive enhancement: detach inline onchange="this.form.submit()" on async filter forms
    asyncForms.forEach(function (form) {
      form.querySelectorAll('select[onchange]').forEach(function (sel) {
        sel.removeAttribute('onchange');
        sel.onchange = null;
      });
      syncResetVisibility(form);
    });

    document.addEventListener('submit', function (ev) {
      var form = ev.target;
      if (!form || form.tagName !== 'FORM') return;

      if (form.hasAttribute('data-async-form')) {
        ev.preventDefault();
        var regionId = form.getAttribute('data-async-target') || '';
        if (!regionId) return;
        var st = getRegionState(regionId);
        if (st.debounceTimer) {
          clearTimeout(st.debounceTimer);
          st.debounceTimer = null;
        }
        syncResetVisibility(form);
        loadRegion(regionId, buildFormUrl(form), 'push');
        return;
      }

      if (form.hasAttribute('data-async-mutate')) {
        ev.preventDefault();
        submitMutation(form);
      }
    });

    document.addEventListener('change', function (ev) {
      var target = ev.target;
      if (!target || target.tagName !== 'SELECT') return;
      var form = target.closest('form[data-async-form]');
      if (!form) return;
      var regionId = form.getAttribute('data-async-target') || '';
      if (!regionId) return;
      syncResetVisibility(form);
      loadRegion(regionId, buildFormUrl(form), 'push');
    });

    document.addEventListener('input', function (ev) {
      var target = ev.target;
      if (!target || target.tagName !== 'INPUT' || target.type !== 'search') return;
      var form = target.closest('form[data-async-form]');
      if (!form) return;
      var regionId = form.getAttribute('data-async-target') || '';
      if (!regionId) return;
      syncResetVisibility(form);
      var st = getRegionState(regionId);
      if (st.debounceTimer) {
        clearTimeout(st.debounceTimer);
      }
      var isNowEmpty = (target.value || '').trim() === '';
      var delay = isNowEmpty ? 80 : 320;
      st.debounceTimer = setTimeout(function () {
        st.debounceTimer = null;
        var nextUrl = buildFormUrl(form);
        if (nextUrl === st.lastLoadedUrl) return;
        loadRegion(regionId, nextUrl, 'replace');
      }, delay);
    });

    // Native <input type="search"> clear button (×) fires 'search' event
    document.addEventListener('search', function (ev) {
      var target = ev.target;
      if (!target || target.tagName !== 'INPUT' || target.type !== 'search') return;
      var form = target.closest('form[data-async-form]');
      if (!form) return;
      var regionId = form.getAttribute('data-async-target') || '';
      if (!regionId) return;
      syncResetVisibility(form);
      var st = getRegionState(regionId);
      if (st.debounceTimer) {
        clearTimeout(st.debounceTimer);
        st.debounceTimer = null;
      }
      var nextUrl = buildFormUrl(form);
      if (nextUrl === st.lastLoadedUrl) return;
      loadRegion(regionId, nextUrl, 'replace');
    });

    // Reusable Async Autocomplete / Suggestions ([data-async-suggest-url])
    document.querySelectorAll('input[data-async-suggest-url]').forEach(function (inp) {
      if (inp._suggestBound) return;
      inp._suggestBound = true;
      var wrap = inp.closest('.async-suggest-wrap') || inp.parentElement;
      if (!wrap) return;
      var listEl = wrap.querySelector('.async-suggest-list');
      if (!listEl) {
        listEl = document.createElement('div');
        listEl.className = 'async-suggest-list';
        listEl.setAttribute('role', 'listbox');
        listEl.setAttribute('hidden', '');
        wrap.appendChild(listEl);
      }
      var suggestUrl = inp.getAttribute('data-async-suggest-url') || '';
      var suggestTimer = null;
      var suggestAbort = null;
      var activeIdx = -1;
      var currentItems = [];

      function closeList() {
        wrap.classList.remove('is-searching');
        listEl.classList.remove('is-open');
        listEl.setAttribute('hidden', '');
        listEl.innerHTML = '';
        activeIdx = -1;
        currentItems = [];
        inp.setAttribute('aria-expanded', 'false');
      }

      function highlightItem(idx) {
        var opts = listEl.querySelectorAll('.async-suggest-item');
        opts.forEach(function (opt, i) {
          opt.classList.toggle('is-active', i === idx);
          opt.setAttribute('aria-selected', i === idx ? 'true' : 'false');
        });
        activeIdx = idx;
      }

      function selectSuggestion(item) {
        if (!item) return;
        inp.value = item.value || item.label || '';
        closeList();
        var form = inp.closest('form[data-async-form]');
        if (form) {
          var regionId = form.getAttribute('data-async-target') || '';
          if (regionId) {
            var st = getRegionState(regionId);
            if (st.debounceTimer) {
              clearTimeout(st.debounceTimer);
              st.debounceTimer = null;
            }
            syncResetVisibility(form);
            loadRegion(regionId, buildFormUrl(form), 'push');
          }
        }
      }

      function renderItems(items) {
        currentItems = Array.isArray(items) ? items : [];
        activeIdx = -1;
        listEl.innerHTML = '';
        if (currentItems.length === 0) {
          closeList();
          return;
        }
        currentItems.forEach(function (item, idx) {
          var btn = document.createElement('button');
          btn.type = 'button';
          btn.className = 'async-suggest-item';
          btn.setAttribute('role', 'option');
          btn.setAttribute('aria-selected', 'false');

          var topRow = document.createElement('div');
          topRow.className = 'async-suggest-top';

          var nameSpan = document.createElement('strong');
          nameSpan.className = 'async-suggest-label';
          nameSpan.textContent = String(item.label || '');
          topRow.appendChild(nameSpan);

          if (item.code) {
            var codeEl = document.createElement('code');
            codeEl.className = 'async-suggest-code';
            codeEl.textContent = String(item.code);
            topRow.appendChild(codeEl);
          }
          btn.appendChild(topRow);

          if (item.sub) {
            var subEl = document.createElement('div');
            subEl.className = 'async-suggest-sub';
            subEl.textContent = String(item.sub);
            btn.appendChild(subEl);
          }

          btn.addEventListener('mousedown', function (ev) {
            ev.preventDefault();
            selectSuggestion(item);
          });
          btn.addEventListener('mouseenter', function () {
            highlightItem(idx);
          });
          listEl.appendChild(btn);
        });
        var wasHidden = listEl.hasAttribute('hidden');
        listEl.removeAttribute('hidden');
        if (wasHidden) {
          listEl.classList.remove('is-open');
          void listEl.offsetWidth;
          listEl.classList.add('is-open');
        }
        inp.setAttribute('aria-expanded', 'true');
      }

      function fetchSuggestions(queryStr) {
        if (!suggestUrl) return;
        if (suggestAbort && typeof suggestAbort.abort === 'function') {
          suggestAbort.abort();
        }
        suggestAbort = typeof AbortController === 'function' ? new AbortController() : null;
        var reqUrl = new URL(suggestUrl, window.location.origin);
        if (queryStr !== '') {
          reqUrl.searchParams.set('q', queryStr);
        }
        var parentForm = inp.closest('form[data-async-form]');
        if (parentForm) {
          parentForm.querySelectorAll('select[name]').forEach(function (sel) {
            var val = (sel.value || '').trim();
            if (val !== '') {
              reqUrl.searchParams.set(sel.name, val);
            }
          });
        }
        wrap.classList.add('is-searching');
        fetch(reqUrl.toString(), {
          method: 'GET',
          headers: {
            'X-PawCarino-Async': 'json',
            'Accept': 'application/json'
          },
          credentials: 'same-origin',
          signal: suggestAbort ? suggestAbort.signal : undefined
        })
          .then(function (r) { return r.ok ? r.json() : null; })
          .then(function (payload) {
            wrap.classList.remove('is-searching');
            if (payload && payload.ok && Array.isArray(payload.suggestions)) {
              renderItems(payload.suggestions);
            } else {
              closeList();
            }
          })
          .catch(function (err) {
            wrap.classList.remove('is-searching');
            if (err && err.name === 'AbortError') return;
            closeList();
          });
      }

      inp.addEventListener('input', function () {
        if (suggestTimer) clearTimeout(suggestTimer);
        var q = (inp.value || '').trim();
        if (q === '') {
          closeList();
          return;
        }
        suggestTimer = setTimeout(function () {
          suggestTimer = null;
          fetchSuggestions(q);
        }, 180);
      });

      inp.addEventListener('focus', function () {
        var q = (inp.value || '').trim();
        if (q !== '' && currentItems.length === 0) {
          fetchSuggestions(q);
        }
      });

      inp.addEventListener('keydown', function (ev) {
        if (listEl.hasAttribute('hidden') || currentItems.length === 0) return;
        if (ev.key === 'ArrowDown') {
          ev.preventDefault();
          highlightItem((activeIdx + 1) % currentItems.length);
        } else if (ev.key === 'ArrowUp') {
          ev.preventDefault();
          highlightItem(activeIdx <= 0 ? currentItems.length - 1 : activeIdx - 1);
        } else if (ev.key === 'Enter' && activeIdx >= 0 && currentItems[activeIdx]) {
          ev.preventDefault();
          selectSuggestion(currentItems[activeIdx]);
        } else if (ev.key === 'Escape') {
          closeList();
        }
      });

      inp.addEventListener('blur', function () {
        setTimeout(closeList, 140);
      });
    });

    document.addEventListener('click', function (ev) {
      if (ev.defaultPrevented || ev.button !== 0 || ev.metaKey || ev.ctrlKey || ev.shiftKey || ev.altKey) return;

      var resetLink = ev.target && ev.target.closest ? ev.target.closest('a[data-async-reset]') : null;
      if (resetLink && resetLink.href) {
        var form = resetLink.closest('form[data-async-form]');
        var resetRegionId = (resetLink.getAttribute('data-async-target'))
          || (form ? form.getAttribute('data-async-target') : '');
        if (resetRegionId && getRegionEl(resetRegionId)) {
          ev.preventDefault();
          if (form) {
            form.querySelectorAll('input:not([type="hidden"]), select').forEach(function (ctrl) {
              ctrl.value = ctrl.getAttribute('data-default-value') || '';
            });
            syncResetVisibility(form);
          }
          loadRegion(resetRegionId, resetLink.href, 'push');
          return;
        }
      }

      var link = ev.target && ev.target.closest ? ev.target.closest('a[href]') : null;
      if (!link || !link.href) return;
      if (link.hasAttribute('download') || (link.target && link.target !== '_self')) return;

      var regionEl = link.closest('[data-async-region]');
      var explicitAsyncLink = link.hasAttribute('data-async-link');
      if (!explicitAsyncLink && (!regionEl || !link.closest('.pagination-bar, nav.pagination-centered, nav.pagination'))) {
        return;
      }

      var parsed;
      try {
        parsed = new URL(link.href, window.location.origin);
      } catch (err) {
        return;
      }
      if (parsed.origin !== window.location.origin || parsed.pathname !== window.location.pathname) {
        return;
      }

      var targetRegionId = link.getAttribute('data-async-target')
        || (regionEl ? regionEl.getAttribute('data-async-region') : '');
      if (!targetRegionId || !getRegionEl(targetRegionId)) return;

      ev.preventDefault();
      if (link.hasAttribute('data-async-clear-form')) {
        document.querySelectorAll('form[data-async-form][data-async-target="' + targetRegionId + '"]').forEach(function (f) {
          f.querySelectorAll('input:not([type="hidden"]), select').forEach(function (ctrl) {
            ctrl.value = ctrl.getAttribute('data-default-value') || '';
          });
          syncResetVisibility(f);
        });
      }
      loadRegion(targetRegionId, parsed.toString(), 'push');
    });

    window.addEventListener('popstate', function () {
      if (window.location.pathname !== initialPathname) {
        window.location.reload();
        return;
      }
      var currentRegions = document.querySelectorAll('[data-async-region]');
      if (currentRegions.length !== 1) {
        window.location.reload();
        return;
      }
      var singleRegionId = currentRegions[0].getAttribute('data-async-region') || '';
      if (!singleRegionId) {
        window.location.reload();
        return;
      }
      syncFormsFromLocation();
      loadRegion(singleRegionId, window.location.href, 'none');
    });

    if (window.PawCarinoUI) {
      window.PawCarinoUI.async = {
        loadRegion: loadRegion,
        submitMutation: submitMutation,
        applyStats: applyStats
      };
    }
  })();

  // ---- Clickable Table Rows (tr[data-row-href]) ---------------------------
  (function initClickableTableRows() {
    document.addEventListener('click', function (ev) {
      if (ev.defaultPrevented || ev.button !== 0 || ev.metaKey || ev.ctrlKey || ev.shiftKey || ev.altKey) return;
      var row = ev.target && ev.target.closest ? ev.target.closest('tr[data-row-href]') : null;
      if (!row) return;
      if (ev.target.closest('a, button, input, select, textarea, label')) return;
      var sel = window.getSelection ? window.getSelection() : null;
      if (sel && sel.type === 'Range' && String(sel).trim() !== '') return;
      var href = row.getAttribute('data-row-href');
      if (href) {
        window.location.href = href;
      }
    });

    document.addEventListener('keydown', function (ev) {
      if (ev.key !== 'Enter' && ev.key !== ' ') return;
      var row = ev.target && ev.target.matches && ev.target.matches('tr[data-row-href]') ? ev.target : null;
      if (!row) return;
      var href = row.getAttribute('data-row-href');
      if (!href) return;
      ev.preventDefault();
      window.location.href = href;
    });
  })();

  // ---- Customer Appointment & Order Detail Modal --------------------------
  (function initCustomerDetailModal() {
    var activeAbort = null;

    if (typeof window.toggleCounterProposePanel !== 'function') {
      window.toggleCounterProposePanel = function (forceState) {
        var panel = document.getElementById('counter-propose-panel');
        var btn = document.getElementById('toggle-counter-propose-btn');
        if (!panel || !btn) return;
        var shouldOpen = (typeof forceState === 'boolean') ? forceState : panel.hasAttribute('hidden');
        if (shouldOpen) {
          panel.removeAttribute('hidden');
          btn.setAttribute('aria-expanded', 'true');
          var dateInput = document.getElementById('counter_proposed_date');
          if (dateInput) dateInput.focus();
        } else {
          panel.setAttribute('hidden', '');
          btn.setAttribute('aria-expanded', 'false');
        }
      };
    }

    function openDetailModal(row, triggerEl) {
      var dlg = document.getElementById('customer-detail-modal');
      var url = row.getAttribute('data-detail-modal-url') || '';
      var fallbackUrl = row.getAttribute('data-detail-modal-fallback') || url.replace(/[?&]modal=1\b/, '');
      if (!dlg || !url || typeof dlg.showModal !== 'function') {
        if (fallbackUrl) window.location.href = fallbackUrl;
        return;
      }

      var titleEl = dlg.querySelector('[data-detail-modal-title-el]');
      var bodyEl = dlg.querySelector('[data-detail-modal-body]');
      if (!bodyEl) {
        if (fallbackUrl) window.location.href = fallbackUrl;
        return;
      }

      if (titleEl) {
        titleEl.textContent = row.getAttribute('data-detail-modal-title') || 'Details';
      }
      bodyEl.innerHTML = '<div class="detail-modal-loading" role="status">Loading details&hellip;</div>';

      if (activeAbort && typeof activeAbort.abort === 'function') {
        activeAbort.abort();
      }
      activeAbort = typeof AbortController === 'function' ? new AbortController() : null;

      dlg._triggerBtn = triggerEl || row;
      if (!dlg.open) {
        document.body.classList.add('has-modal-open');
        dlg.showModal();
      }
      bodyEl.scrollTop = 0;

      fetch(url, {
        headers: { 'X-Requested-With': 'XMLHttpRequest' },
        credentials: 'same-origin',
        signal: activeAbort ? activeAbort.signal : undefined
      })
        .then(function (resp) {
          if (!resp.ok) throw new Error('HTTP ' + resp.status);
          return resp.text();
        })
        .then(function (html) {
          bodyEl.innerHTML = html;
          bodyEl.scrollTop = 0;
        })
        .catch(function (err) {
          if (err && err.name === 'AbortError') return;
          if (dlg.open) dlg.close();
          if (fallbackUrl) window.location.href = fallbackUrl;
        });
    }

    document.addEventListener('click', function (ev) {
      if (ev.defaultPrevented || ev.button !== 0 || ev.metaKey || ev.ctrlKey || ev.shiftKey || ev.altKey) return;
      var row = ev.target && ev.target.closest ? ev.target.closest('[data-detail-modal-url]') : null;
      if (!row) return;
      var interactive = ev.target.closest('a, button, input, select, textarea, label');
      if (interactive && !interactive.hasAttribute('data-detail-modal-trigger')) return;
      var sel = window.getSelection ? window.getSelection() : null;
      if (!interactive && sel && sel.type === 'Range' && String(sel).trim() !== '') return;
      ev.preventDefault();
      openDetailModal(row, interactive || row);
    });

    document.addEventListener('keydown', function (ev) {
      if (ev.key !== 'Enter' && ev.key !== ' ') return;
      var row = ev.target && ev.target.matches && ev.target.matches('[data-detail-modal-url]') ? ev.target : null;
      if (!row) return;
      ev.preventDefault();
      openDetailModal(row, row);
    });

    document.addEventListener('submit', function (ev) {
      var form = ev.target;
      if (!form || !form.id) return;
      if (form.id === 'accept-proposal-form') {
        var btn = form.querySelector('#accept-proposal-btn');
        if (form._submitting) { ev.preventDefault(); return; }
        form._submitting = true;
        if (btn) {
          btn.setAttribute('disabled', 'disabled');
          btn.textContent = 'Confirming Schedule...';
        }
      } else if (form.id === 'counter-propose-form') {
        var cbtn = form.querySelector('#counter-propose-submit-btn');
        if (form._submitting) { ev.preventDefault(); return; }
        form._submitting = true;
        if (cbtn) {
          cbtn.setAttribute('disabled', 'disabled');
          cbtn.textContent = 'Sending Proposal...';
        }
      }
    });
  })();

  // ---- Delivery Re-Dispatch Accuracy Checklist Toggle ---------------------
  (function initDeliveryRedispatchToggle() {
    function syncConfirmBtn(form) {
      if (!form) return;
      var panel = form.querySelector('[data-dlv-redispatch-panel]');
      var submitBtn = form.querySelector('[data-dlv-confirm-redispatch]');
      if (!panel || !submitBtn) return;
      var checks = panel.querySelectorAll('input[type="checkbox"][required]');
      var allChecked = checks.length > 0;
      for (var i = 0; i < checks.length; i++) {
        if (!checks[i].checked) {
          allChecked = false;
          break;
        }
      }
      submitBtn.disabled = !allChecked;
    }

    document.addEventListener('change', function (ev) {
      var chk = ev.target && ev.target.matches && ev.target.matches('[data-dlv-redispatch-panel] input[type="checkbox"]') ? ev.target : null;
      if (!chk) return;
      syncConfirmBtn(chk.closest('[data-dlv-redispatch-form]'));
    });

    document.addEventListener('click', function (ev) {
      var openBtn = ev.target && ev.target.closest ? ev.target.closest('[data-dlv-open-redispatch]') : null;
      if (openBtn) {
        var form = openBtn.closest('[data-dlv-redispatch-form]');
        if (!form) return;
        var trig = form.querySelector('[data-dlv-redispatch-trigger]');
        var panel = form.querySelector('[data-dlv-redispatch-panel]');
        if (trig) trig.setAttribute('hidden', '');
        if (panel) {
          panel.removeAttribute('hidden');
          syncConfirmBtn(form);
          var firstChk = panel.querySelector('input[type="checkbox"]');
          if (firstChk && typeof firstChk.focus === 'function') firstChk.focus();
        }
        return;
      }

      var cancelBtn = ev.target && ev.target.closest ? ev.target.closest('[data-dlv-cancel-redispatch]') : null;
      if (cancelBtn) {
        var cForm = cancelBtn.closest('[data-dlv-redispatch-form]');
        if (!cForm) return;
        var cTrig = cForm.querySelector('[data-dlv-redispatch-trigger]');
        var cPanel = cForm.querySelector('[data-dlv-redispatch-panel]');
        if (cPanel) {
          cPanel.querySelectorAll('input[type="checkbox"]').forEach(function (chk) { chk.checked = false; });
          cPanel.setAttribute('hidden', '');
        }
        syncConfirmBtn(cForm);
        if (cTrig) cTrig.removeAttribute('hidden');
      }
    });
  })();

  // ---- Delivery Failure Reason Pop-up Modal -------------------------------
  (function initDeliveryFailModal() {
    function syncFailSubmitBtn(dlg) {
      if (!dlg) return;
      var select = dlg.querySelector('#delivery-fail-reason-select');
      var submitBtn = dlg.querySelector('[data-dlv-fail-submit]');
      if (!select || !submitBtn) return;
      submitBtn.disabled = (select.value.trim() === '');
    }

    document.addEventListener('click', function (ev) {
      var btn = ev.target && ev.target.closest ? ev.target.closest('[data-dlv-open-fail-modal]') : null;
      if (!btn) return;
      var dlg = document.getElementById('delivery-fail-modal');
      var form = document.getElementById('delivery-fail-form');
      if (!dlg || !form) return;

      var ordId = btn.getAttribute('data-order-id') || '';
      var attNum = btn.getAttribute('data-fail-attempt') || '1';
      var maxAtt = btn.getAttribute('data-fail-max') || '4';
      var isFinal = btn.getAttribute('data-fail-final') === '1';

      form.setAttribute('action', '/delivery/orders/' + ordId + '/fail');
      var errBox = form.querySelector('[data-async-form-errors]');
      if (errBox) {
        errBox.textContent = '';
        errBox.setAttribute('hidden', '');
      }

      var subtitle = dlg.querySelector('[data-dlv-fail-subtitle]');
      if (subtitle) {
        subtitle.textContent = 'Select a failure reason for Order #ORD-' + ordId + ' (Attempt ' + attNum + ' of ' + maxAtt + ').';
      }

      var finalWarn = dlg.querySelector('[data-dlv-fail-final-warning]');
      if (finalWarn) {
        if (isFinal) finalWarn.removeAttribute('hidden');
        else finalWarn.setAttribute('hidden', '');
      }

      var select = dlg.querySelector('#delivery-fail-reason-select');
      if (select) {
        select.value = '';
      }
      syncFailSubmitBtn(dlg);

      bindDialogModalsIn(dlg.parentElement || document);
      dlg._triggerBtn = btn;
      document.body.classList.add('has-modal-open');
      if (!dlg.open && typeof dlg.showModal === 'function') {
        dlg.showModal();
      }
      if (select && typeof select.focus === 'function') {
        setTimeout(function () { select.focus(); }, 40);
      }
    });

    document.addEventListener('change', function (ev) {
      var select = ev.target && ev.target.id === 'delivery-fail-reason-select' ? ev.target : null;
      if (!select) return;
      syncFailSubmitBtn(select.closest('dialog'));
    });

    document.addEventListener('pawcarino:paginated', function () {
      var dlg = document.getElementById('delivery-fail-modal');
      if (dlg && dlg.open) {
        dlg.close();
      }
    });
  })();

  // ---- Receptionist Attendance History Monthly Calendar Modal ----
  (function initReceptionistAttendanceCalendar() {
    var calRoot = document.querySelector('[data-att-calendar]');
    if (!calRoot) return;

    var gridEl = calRoot.querySelector('[data-att-cal-grid]');
    var labelEl = calRoot.querySelector('[data-att-cal-month-label]');
    var summaryEl = calRoot.querySelector('[data-att-cal-summary]');
    var prevBtn = calRoot.querySelector('[data-att-cal-prev]');
    var nextBtn = calRoot.querySelector('[data-att-cal-next]');
    var dataEl = calRoot.querySelector('[data-att-approved-dates]');
    if (!gridEl || !labelEl || !prevBtn || !nextBtn) return;

    var businessDate = (calRoot.getAttribute('data-business-date') || '').trim();
    var viewYear = parseInt(calRoot.getAttribute('data-initial-year') || '', 10);
    var viewMonth = parseInt(calRoot.getAttribute('data-initial-month') || '', 10); // 1..12
    if (!viewYear || !viewMonth || viewMonth < 1 || viewMonth > 12) return;

    var approvedMap = Object.create(null);
    if (dataEl) {
      try {
        var parsed = JSON.parse(dataEl.textContent || '[]');
        if (Array.isArray(parsed)) {
          parsed.forEach(function (d) {
            if (typeof d === 'string' && /^\d{4}-\d{2}-\d{2}$/.test(d)) {
              approvedMap[d] = true;
            }
          });
        }
      } catch (e) {
        // Keep empty map on malformed JSON
      }
    }

    var monthNames = [
      'January', 'February', 'March', 'April', 'May', 'June',
      'July', 'August', 'September', 'October', 'November', 'December'
    ];

    function pad2(n) {
      return n < 10 ? '0' + n : '' + n;
    }

    function renderMonth(year, month1Based) {
      var monthIdx = month1Based - 1;
      // Use Date.UTC so weekday alignment and month length never drift with browser timezone
      var firstDow = new Date(Date.UTC(year, monthIdx, 1)).getUTCDay();
      var daysInMonth = new Date(Date.UTC(year, monthIdx + 1, 0)).getUTCDate();
      var monthName = monthNames[monthIdx] || '';
      var monthTitle = monthName + ' ' + year;

      labelEl.textContent = monthTitle;

      var frag = document.createDocumentFragment();
      for (var blank = 0; blank < firstDow; blank++) {
        var emptyCell = document.createElement('div');
        emptyCell.className = 'att-cal-cell is-empty';
        emptyCell.setAttribute('aria-hidden', 'true');
        frag.appendChild(emptyCell);
      }

      var approvedCount = 0;
      for (var day = 1; day <= daysInMonth; day++) {
        var iso = year + '-' + pad2(month1Based) + '-' + pad2(day);
        var isApproved = !!approvedMap[iso];
        var isToday = businessDate !== '' && iso === businessDate;
        if (isApproved) approvedCount++;

        var cell = document.createElement('div');
        var cls = 'att-cal-cell';
        if (isApproved) cls += ' is-attended';
        if (isToday) cls += ' is-today';
        cell.className = cls;
        cell.setAttribute('role', 'gridcell');
        cell.setAttribute('data-date', iso);
        cell.setAttribute(
          'aria-label',
          monthName + ' ' + day + ', ' + year + (isApproved ? ' — Approved attendance' : '')
        );

        var numSpan = document.createElement('span');
        numSpan.textContent = String(day);
        cell.appendChild(numSpan);
        frag.appendChild(cell);
      }

      gridEl.textContent = '';
      gridEl.appendChild(frag);

      if (summaryEl) {
        summaryEl.textContent =
          approvedCount + ' approved ' + (approvedCount === 1 ? 'day' : 'days') + ' in ' + monthTitle;
      }
    }

    prevBtn.addEventListener('click', function () {
      viewMonth -= 1;
      if (viewMonth < 1) {
        viewMonth = 12;
        viewYear -= 1;
      }
      renderMonth(viewYear, viewMonth);
    });

    nextBtn.addEventListener('click', function () {
      viewMonth += 1;
      if (viewMonth > 12) {
        viewMonth = 1;
        viewYear += 1;
      }
      renderMonth(viewYear, viewMonth);
    });
  })();

  // Landing Page Discovery Search Combobox (up to 3 animated suggestion rows)
  (function initHomeSearchCombobox() {
    document.querySelectorAll('[data-home-search-combobox]').forEach(function (form) {
      if (form._homeComboBound) return;
      form._homeComboBound = true;

      var input = form.querySelector('[data-home-suggest-input]');
      var panel = form.querySelector('[data-home-suggest-panel]');
      if (!input || !panel) return;

      var suggestUrl = form.getAttribute('data-suggest-url') || '/search/suggestions';
      var maxRows = Math.min(3, Math.max(1, parseInt(form.getAttribute('data-max-suggestions') || '3', 10) || 3));

      var cache = {};
      var currentItems = [];
      var activeIdx = -1;
      var debounceTimer = null;
      var closeTimer = null;
      var skelTimer = null;
      var abortCtrl = null;
      var lastRenderedQuery = null;

      function cancelCloseTimer() {
        if (closeTimer) {
          clearTimeout(closeTimer);
          closeTimer = null;
        }
      }

      function cancelSkelTimer() {
        if (skelTimer) {
          clearTimeout(skelTimer);
          skelTimer = null;
        }
      }

      function setLoading(isLoading) {
        form.classList.toggle('is-loading', !!isLoading);
      }

      function openPanel() {
        cancelCloseTimer();
        panel.classList.remove('is-closing');
        panel.hidden = false;
        form.classList.add('is-open');
        input.setAttribute('aria-expanded', 'true');
      }

      function closePanel(immediate) {
        cancelSkelTimer();
        form.classList.remove('is-open');
        input.setAttribute('aria-expanded', 'false');
        input.removeAttribute('aria-activedescendant');
        activeIdx = -1;
        if (panel.hidden) return;

        if (immediate) {
          cancelCloseTimer();
          panel.classList.remove('is-closing');
          panel.hidden = true;
          return;
        }

        cancelCloseTimer();
        panel.classList.add('is-closing');
        closeTimer = setTimeout(function () {
          closeTimer = null;
          panel.classList.remove('is-closing');
          panel.hidden = true;
        }, 130);
      }

      function highlightRow(idx) {
        var rows = panel.querySelectorAll('.home-suggest-row');
        if (!rows.length) {
          activeIdx = -1;
          input.removeAttribute('aria-activedescendant');
          return;
        }
        activeIdx = idx;
        rows.forEach(function (row, i) {
          var isAct = i === activeIdx;
          row.classList.toggle('is-active', isAct);
          row.setAttribute('aria-selected', isAct ? 'true' : 'false');
          if (isAct && row.id) {
            input.setAttribute('aria-activedescendant', row.id);
          }
        });
        if (activeIdx < 0) {
          input.removeAttribute('aria-activedescendant');
        }
      }

      function appendHighlightedText(container, text, query) {
        var raw = String(text || '');
        var q = String(query || '').trim();
        if (!q) {
          container.textContent = raw;
          return;
        }
        var lowerRaw = raw.toLowerCase();
        var lowerQ = q.toLowerCase();
        var matchPos = lowerRaw.indexOf(lowerQ);
        if (matchPos === -1) {
          container.textContent = raw;
          return;
        }
        if (matchPos > 0) {
          container.appendChild(document.createTextNode(raw.slice(0, matchPos)));
        }
        var mark = document.createElement('mark');
        mark.textContent = raw.slice(matchPos, matchPos + q.length);
        container.appendChild(mark);
        if (matchPos + q.length < raw.length) {
          container.appendChild(document.createTextNode(raw.slice(matchPos + q.length)));
        }
      }

      function selectItem(item) {
        if (!item) return;
        input.value = String(item.value || item.label || '');
        closePanel(true);
        if (typeof item.url === 'string' && item.url.charAt(0) === '/') {
          window.location.assign(item.url);
        } else {
          form.submit();
        }
      }

      function renderSkeleton() {
        var frag = document.createDocumentFragment();
        for (var i = 0; i < maxRows; i++) {
          var row = document.createElement('div');
          row.className = 'home-suggest-skel-row';
          row.setAttribute('aria-hidden', 'true');
          var t = document.createElement('div');
          t.className = 'home-suggest-skel-line is-title';
          var m = document.createElement('div');
          m.className = 'home-suggest-skel-line is-meta';
          row.appendChild(t);
          row.appendChild(m);
          frag.appendChild(row);
        }
        panel.textContent = '';
        panel.appendChild(frag);
        openPanel();
      }

      function renderSuggestions(items, query) {
        cancelSkelTimer();
        var list = Array.isArray(items) ? items.slice(0, maxRows) : [];
        currentItems = list;
        activeIdx = -1;
        input.removeAttribute('aria-activedescendant');
        lastRenderedQuery = query;

        panel.textContent = '';

        if (list.length === 0) {
          if (query === '') {
            closePanel(true);
            return;
          }
          var empty = document.createElement('div');
          empty.className = 'home-suggest-empty';
          empty.textContent = 'No matching products or services for “' + query + '”.';
          panel.appendChild(empty);
          openPanel();
          return;
        }

        var frag = document.createDocumentFragment();
        list.forEach(function (item, idx) {
          var row = document.createElement('button');
          row.type = 'button';
          row.id = 'home-suggest-opt-' + idx;
          row.className = 'home-suggest-row';
          row.setAttribute('role', 'option');
          row.setAttribute('aria-selected', 'false');
          row.style.setProperty('--row-index', String(idx));

          var main = document.createElement('span');
          main.className = 'home-suggest-main';

          var top = document.createElement('span');
          top.className = 'home-suggest-top';

          var title = document.createElement('span');
          title.className = 'home-suggest-title';
          appendHighlightedText(title, item.label || '', query);
          top.appendChild(title);

          if (item.badge) {
            var badge = document.createElement('span');
            var badgeType = item.type === 'medical' ? 'is-medical' : (item.type === 'grooming' ? 'is-grooming' : 'is-product');
            badge.className = 'home-suggest-badge ' + badgeType;
            badge.textContent = String(item.badge);
            top.appendChild(badge);
          }

          main.appendChild(top);

          if (item.meta) {
            var meta = document.createElement('span');
            meta.className = 'home-suggest-meta';
            meta.textContent = String(item.meta);
            main.appendChild(meta);
          }

          var arrow = document.createElement('span');
          arrow.className = 'home-suggest-arrow';
          arrow.setAttribute('aria-hidden', 'true');
          arrow.textContent = '→';

          row.appendChild(main);
          row.appendChild(arrow);

          row.addEventListener('mousedown', function (ev) {
            ev.preventDefault();
            selectItem(item);
          });
          row.addEventListener('mouseenter', function () {
            highlightRow(idx);
          });

          frag.appendChild(row);
        });

        panel.appendChild(frag);
        openPanel();
      }

      function fetchSuggestions(query) {
        var key = query.toLowerCase();
        if (Object.prototype.hasOwnProperty.call(cache, key)) {
          setLoading(false);
          renderSuggestions(cache[key], query);
          return;
        }

        if (abortCtrl && typeof abortCtrl.abort === 'function') {
          abortCtrl.abort();
        }
        abortCtrl = typeof AbortController === 'function' ? new AbortController() : null;

        setLoading(true);
        cancelSkelTimer();
        if (panel.hidden || currentItems.length === 0) {
          skelTimer = setTimeout(function () {
            skelTimer = null;
            if (document.activeElement === input) {
              renderSkeleton();
            }
          }, 90);
        }

        var url = new URL(suggestUrl, window.location.origin);
        if (query !== '') {
          url.searchParams.set('q', query);
        }

        fetch(url.toString(), {
          method: 'GET',
          headers: {
            'X-PawCarino-Async': 'json',
            'Accept': 'application/json'
          },
          credentials: 'same-origin',
          signal: abortCtrl ? abortCtrl.signal : undefined
        })
          .then(function (resp) {
            return resp.ok ? resp.json() : null;
          })
          .then(function (payload) {
            setLoading(false);
            if (!payload || !payload.ok || !Array.isArray(payload.suggestions)) {
              closePanel(false);
              return;
            }
            var sliced = payload.suggestions.slice(0, maxRows);
            cache[key] = sliced;
            if (document.activeElement === input && (input.value || '').trim() === query) {
              renderSuggestions(sliced, query);
            }
          })
          .catch(function (err) {
            if (err && err.name === 'AbortError') return;
            setLoading(false);
            cancelSkelTimer();
            closePanel(false);
          });
      }

      input.addEventListener('focus', function () {
        var q = (input.value || '').trim();
        if (!panel.hidden && lastRenderedQuery === q) {
          return;
        }
        fetchSuggestions(q);
      });

      input.addEventListener('input', function () {
        if (debounceTimer) clearTimeout(debounceTimer);
        var q = (input.value || '').trim();
        debounceTimer = setTimeout(function () {
          debounceTimer = null;
          fetchSuggestions(q);
        }, 150);
      });

      input.addEventListener('keydown', function (ev) {
        if (ev.key === 'Escape') {
          if (!panel.hidden) {
            ev.preventDefault();
            closePanel(false);
          }
          return;
        }

        if (ev.key === 'ArrowDown') {
          ev.preventDefault();
          if (panel.hidden) {
            fetchSuggestions((input.value || '').trim());
            return;
          }
          if (currentItems.length > 0) {
            highlightRow((activeIdx + 1) % currentItems.length);
          }
          return;
        }

        if (ev.key === 'ArrowUp') {
          if (panel.hidden || currentItems.length === 0) return;
          ev.preventDefault();
          highlightRow(activeIdx <= 0 ? currentItems.length - 1 : activeIdx - 1);
          return;
        }

        if (ev.key === 'Enter' && !panel.hidden && activeIdx >= 0 && currentItems[activeIdx]) {
          ev.preventDefault();
          selectItem(currentItems[activeIdx]);
        }
      });

      input.addEventListener('blur', function () {
        setTimeout(function () {
          if (!form.contains(document.activeElement)) {
            closePanel(false);
          }
        }, 140);
      });

      document.addEventListener('mousedown', function (ev) {
        if (!form.contains(ev.target)) {
          closePanel(false);
        }
      });
    });
  })();
})();


// ---- Customer Notification Bell Dropdown --------------------------------
(function () {
  var wrap = document.querySelector('[data-notif-wrap]');
  if (!wrap) return;
  var toggleBtn = wrap.querySelector('[data-notif-toggle]');
  var badgeEl = wrap.querySelector('[data-notif-badge]');
  var markAllBtn = wrap.querySelector('[data-notif-mark-all]');
  var items = wrap.querySelectorAll('[data-notif-item]');

  var setOpen = function (open) {
    wrap.classList.toggle('is-open', open);
    if (toggleBtn) {
      toggleBtn.setAttribute('aria-expanded', open ? 'true' : 'false');
    }
  };

  var updateBadge = function (count) {
    var n = Math.max(0, parseInt(count, 10) || 0);
    if (badgeEl) {
      if (n > 0) {
        badgeEl.textContent = n > 99 ? '99+' : String(n);
        badgeEl.removeAttribute('hidden');
      } else {
        badgeEl.textContent = '0';
        badgeEl.setAttribute('hidden', '');
      }
    }
    if (markAllBtn && n === 0) {
      markAllBtn.setAttribute('hidden', '');
    }
    if (toggleBtn) {
      toggleBtn.setAttribute('aria-label', n > 0 ? ('Notifications (' + n + ' unread)') : 'Notifications');
    }
  };

  var getCsrf = function () {
    return wrap.getAttribute('data-csrf-token') || '';
  };

  if (toggleBtn) {
    toggleBtn.addEventListener('click', function (ev) {
      ev.stopPropagation();
      setOpen(!wrap.classList.contains('is-open'));
    });
  }

  document.addEventListener('mousedown', function (ev) {
    if (!wrap.contains(ev.target)) {
      setOpen(false);
    }
  });

  document.addEventListener('keydown', function (ev) {
    if (ev.key === 'Escape' && wrap.classList.contains('is-open')) {
      setOpen(false);
    }
  });

  if (markAllBtn) {
    markAllBtn.addEventListener('click', function () {
      markAllBtn.disabled = true;
      var body = new URLSearchParams();
      body.append('csrf_token', getCsrf());
      fetch('/notifications/mark-all-read', {
        method: 'POST',
        headers: {
          'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8',
          'X-Requested-With': 'XMLHttpRequest',
          'Accept': 'application/json'
        },
        body: body.toString(),
        credentials: 'same-origin'
      })
        .then(function (r) {
          if (!r.ok) throw new Error('HTTP ' + r.status);
          return r.json();
        })
        .then(function (data) {
          if (data && data.csrf_token) {
            wrap.setAttribute('data-csrf-token', data.csrf_token);
          }
          if (data && data.ok) {
            items.forEach(function (el) { el.classList.remove('is-unread'); });
            updateBadge(0);
          } else {
            markAllBtn.disabled = false;
          }
        })
        .catch(function () {
          markAllBtn.disabled = false;
        });
    });
  }

  items.forEach(function (el) {
    el.addEventListener('click', function (ev) {
      if (!el.classList.contains('is-unread')) return;
      var nid = el.getAttribute('data-notif-id');
      if (!nid) return;
      var targetHref = el.getAttribute('href') || '/orders';
      ev.preventDefault();
      el.classList.remove('is-unread');
      var body = new URLSearchParams();
      body.append('csrf_token', getCsrf());
      fetch('/notifications/' + encodeURIComponent(nid) + '/read', {
        method: 'POST',
        headers: {
          'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8',
          'X-Requested-With': 'XMLHttpRequest',
          'Accept': 'application/json'
        },
        body: body.toString(),
        credentials: 'same-origin',
        keepalive: true
      })
        .then(function (r) { return r.ok ? r.json() : null; })
        .then(function (data) {
          if (data && data.csrf_token) {
            wrap.setAttribute('data-csrf-token', data.csrf_token);
          }
          if (data && typeof data.unread_count !== 'undefined') {
            updateBadge(data.unread_count);
          }
        })
        .catch(function () {})
        .finally(function () {
          window.location.href = targetHref;
        });
    });
  });
})();

// ---- System Administrator Consolidated "New account" Modal ----
(function () {
  'use strict';

  document.querySelectorAll('form[data-sa-account-form]').forEach(function (form) {
    if (form._saAccountBound) return;
    form._saAccountBound = true;

    var typeInput = form.querySelector('[data-sa-account-type-input]');
    var tabs = form.querySelectorAll('[data-sa-type-tab]');
    var hintEl = form.querySelector('[data-sa-type-hint]');
    var submitBtn = form.querySelector('[data-sa-submit-btn]');
    var empSection = form.querySelector('[data-sa-employee-fields]');
    var unitSelect = form.querySelector('[data-unit-select]');
    var posSelect = form.querySelector('[data-position-select]');

    var hints = {
      employee: 'Creates a business-unit employee account with scoped workspace role(s).',
      customer: 'Creates an active customer profile with email sign-in.',
      delivery: 'Creates a cross-unit Delivery Personnel account operating across all business units.'
    };
    var labels = {
      employee: 'Create Employee Account',
      customer: 'Create Customer Account',
      delivery: 'Create Delivery Personnel'
    };

    function setAccountType(nextType) {
      if (nextType !== 'employee' && nextType !== 'customer' && nextType !== 'delivery') {
        nextType = 'employee';
      }
      if (typeInput) {
        typeInput.value = nextType;
      }
      tabs.forEach(function (tab) {
        var isAct = tab.getAttribute('data-sa-type-tab') === nextType;
        tab.classList.toggle('is-active', isAct);
        tab.setAttribute('aria-selected', isAct ? 'true' : 'false');
      });
      if (hintEl) {
        hintEl.textContent = hints[nextType] || '';
      }
      if (submitBtn) {
        submitBtn.textContent = labels[nextType] || 'Create Account';
      }
      var isEmp = nextType === 'employee';
      if (empSection) {
        if (isEmp) {
          empSection.removeAttribute('hidden');
        } else {
          empSection.setAttribute('hidden', 'hidden');
        }
      }
      if (unitSelect) {
        unitSelect.disabled = !isEmp;
        unitSelect.required = isEmp;
        if (isEmp) {
          unitSelect.dispatchEvent(new Event('change', { bubbles: true }));
        }
      }
      if (posSelect && !isEmp) {
        posSelect.disabled = true;
        posSelect.required = false;
      }
      if (!isEmp && empSection) {
        empSection.querySelectorAll('input[type="checkbox"][name="roles[]"]').forEach(function (cb) {
          cb.disabled = true;
        });
      }
    }

    tabs.forEach(function (tab) {
      tab.addEventListener('click', function () {
        setAccountType(tab.getAttribute('data-sa-type-tab') || 'employee');
      });
    });

    setAccountType(typeInput ? (typeInput.value || 'employee') : 'employee');
  });

  // ---- Delivery Personnel Application Modal (3-Part Live Camera Capture) ----
  (function initDeliveryApplicationModal() {
    var dlg = document.getElementById('delivery-application-modal');
    if (!dlg) return;
    var wizard = dlg.querySelector('[data-delivery-app-wizard]');
    if (!wizard) return;

    var submitUrl = wizard.getAttribute('data-submit-url') || '/profile/rider-application';
    var csrfToken = wizard.getAttribute('data-csrf-token') || '';

    var panels = {
      personal: wizard.querySelector('[data-da-panel="personal"]'),
      plate: wizard.querySelector('[data-da-panel="plate"]'),
      license: wizard.querySelector('[data-da-panel="license"]'),
      done: wizard.querySelector('[data-da-panel="done"]')
    };

    var fields = {
      last_name: wizard.querySelector('[data-da-field="last_name"]'),
      first_name: wizard.querySelector('[data-da-field="first_name"]'),
      middle_name: wizard.querySelector('[data-da-field="middle_name"]'),
      phone_number: wizard.querySelector('[data-da-field="phone_number"]'),
      plate_number: wizard.querySelector('[data-da-field="plate_number"]')
    };

    var videoEl = wizard.querySelector('[data-da-video]');
    var snapshotEl = wizard.querySelector('[data-da-snapshot]');
    var cameraViewport = wizard.querySelector('.delivery-app-camera-viewport');
    var cameraStatusEl = wizard.querySelector('[data-da-camera-status]');
    var cameraMsgEl = wizard.querySelector('[data-da-camera-msg]');
    var captureBtn = wizard.querySelector('[data-da-capture]');
    var retryCamBtn = wizard.querySelector('[data-da-retry-camera]');
    var doneMsgEl = wizard.querySelector('[data-da-done-message]');

    var currentPanel = 'personal';
    var mediaStream = null;
    var capturedBlob = null;
    var capturedObjectUrl = null;
    var isSubmitting = false;

    function triggerConfirmShake(btn) {
      if (!btn) return;
      btn.classList.remove('is-shaking');
      void btn.offsetWidth;
      btn.classList.add('is-shaking');
      var clear = function () {
        btn.classList.remove('is-shaking');
      };
      btn.addEventListener('animationend', clear, { once: true });
      window.setTimeout(clear, 420);
    }

    function setFieldError(name, message) {
      var errEl = wizard.querySelector('[data-da-error="' + name + '"]');
      var inputEl = fields[name] || null;
      if (errEl) {
        if (message) {
          errEl.textContent = message;
          errEl.removeAttribute('hidden');
        } else {
          errEl.textContent = '';
          errEl.setAttribute('hidden', '');
        }
      }
      if (inputEl) {
        inputEl.classList.toggle('is-invalid', Boolean(message));
      }
      if (name === 'license_photo' && cameraViewport) {
        cameraViewport.classList.toggle('is-invalid', Boolean(message));
      }
    }

    function clearErrors(names) {
      names.forEach(function (n) { setFieldError(n, ''); });
    }

    function stopCameraStream() {
      if (mediaStream) {
        mediaStream.getTracks().forEach(function (track) {
          try { track.stop(); } catch (e) {}
        });
        mediaStream = null;
      }
      if (videoEl) {
        try { videoEl.pause(); } catch (e) {}
        videoEl.srcObject = null;
      }
    }

    function showCameraStatus(message, showRetry) {
      if (cameraMsgEl) cameraMsgEl.textContent = message;
      if (cameraStatusEl) cameraStatusEl.removeAttribute('hidden');
      if (retryCamBtn) {
        if (showRetry) retryCamBtn.removeAttribute('hidden');
        else retryCamBtn.setAttribute('hidden', '');
      }
      if (videoEl) videoEl.setAttribute('hidden', '');
    }

    function hideCameraStatus() {
      if (cameraStatusEl) cameraStatusEl.setAttribute('hidden', '');
    }

    function startCameraStream() {
      stopCameraStream();
      setFieldError('license_photo', '');
      setFieldError('submit', '');

      if (capturedBlob && capturedObjectUrl) {
        hideCameraStatus();
        if (videoEl) videoEl.setAttribute('hidden', '');
        if (snapshotEl) {
          snapshotEl.src = capturedObjectUrl;
          snapshotEl.removeAttribute('hidden');
        }
        if (captureBtn) {
          captureBtn.textContent = 'Retake';
          captureBtn.disabled = false;
        }
        return;
      }

      if (snapshotEl) snapshotEl.setAttribute('hidden', '');
      if (captureBtn) {
        captureBtn.textContent = 'Capture Photo';
        captureBtn.disabled = true;
      }

      if (!navigator.mediaDevices || typeof navigator.mediaDevices.getUserMedia !== 'function') {
        showCameraStatus('Live camera capture is unavailable in this browser or context. Please use a device with a camera over HTTPS or localhost.', false);
        return;
      }

      showCameraStatus('Starting camera…', false);

      var requestStream = function () {
        return navigator.mediaDevices.getUserMedia({
          video: { facingMode: 'environment' },
          audio: false
        }).catch(function (err) {
          if (err && (err.name === 'NotAllowedError' || err.name === 'PermissionDeniedError')) {
            throw err;
          }
          return navigator.mediaDevices.getUserMedia({ video: true, audio: false });
        });
      };

      requestStream().then(function (stream) {
        if (!dlg.open || currentPanel !== 'license') {
          stream.getTracks().forEach(function (t) { try { t.stop(); } catch (e) {} });
          return;
        }
        mediaStream = stream;
        hideCameraStatus();
        if (videoEl) {
          videoEl.removeAttribute('hidden');
          videoEl.srcObject = stream;
          var playPromise = videoEl.play();
          if (playPromise && typeof playPromise.catch === 'function') {
            playPromise.catch(function () {});
          }
        }
        if (captureBtn) {
          captureBtn.textContent = 'Capture Photo';
          captureBtn.disabled = false;
        }
      }).catch(function (err) {
        var msg = 'Unable to access your camera. Please check camera permissions and try again.';
        if (err && (err.name === 'NotAllowedError' || err.name === 'PermissionDeniedError')) {
          msg = 'Camera permission was denied. Please allow camera access in your browser settings, then click Retry Camera.';
        } else if (err && (err.name === 'NotFoundError' || err.name === 'DevicesNotFoundError')) {
          msg = 'No camera was detected on this device. A live camera is required to capture your Driver\'s License.';
        } else if (err && err.name === 'NotReadableError') {
          msg = 'Your camera is currently in use by another application. Close the other app and click Retry Camera.';
        }
        showCameraStatus(msg, true);
        if (captureBtn) {
          captureBtn.textContent = 'Capture Photo';
          captureBtn.disabled = true;
        }
      });
    }

    function showPanel(targetName, direction) {
      var prev = panels[currentPanel];
      var next = panels[targetName];
      if (!next) return;

      if (currentPanel === 'license' && targetName !== 'license') {
        stopCameraStream();
      }

      Object.keys(panels).forEach(function (key) {
        var p = panels[key];
        if (!p) return;
        p.classList.remove('is-active', 'is-entering-forward', 'is-entering-back');
        if (key !== targetName) {
          p.setAttribute('hidden', '');
        }
      });

      next.removeAttribute('hidden');
      next.classList.add('is-active');
      if (direction === 'forward') {
        next.classList.add('is-entering-forward');
      } else if (direction === 'back') {
        next.classList.add('is-entering-back');
      }

      currentPanel = targetName;

      if (targetName === 'license') {
        startCameraStream();
      } else if (targetName === 'personal' && fields.last_name) {
        fields.last_name.focus();
      } else if (targetName === 'plate' && fields.plate_number) {
        fields.plate_number.focus();
      }
    }

    function validatePersonal() {
      clearErrors(['last_name', 'first_name', 'middle_name', 'phone_number']);
      var ok = true;
      var lastVal = fields.last_name ? fields.last_name.value.trim() : '';
      var firstVal = fields.first_name ? fields.first_name.value.trim() : '';
      var phoneVal = fields.phone_number ? fields.phone_number.value.trim() : '';

      if (!lastVal) {
        setFieldError('last_name', 'Last Name is required.');
        ok = false;
      }
      if (!firstVal) {
        setFieldError('first_name', 'First Name is required.');
        ok = false;
      }
      if (!phoneVal) {
        setFieldError('phone_number', 'Phone Number is required.');
        ok = false;
      }
      return ok;
    }

    function validatePlate() {
      clearErrors(['plate_number']);
      var plateVal = fields.plate_number ? fields.plate_number.value.trim() : '';
      if (!plateVal) {
        setFieldError('plate_number', 'Plate Number is required.');
        return false;
      }
      if (plateVal.length > 6) {
        setFieldError('plate_number', 'Plate number must not exceed 6 characters.');
        return false;
      }
      return true;
    }

    function updatePageStatusToPending(appId, plateVal) {
      var card = document.querySelector('[data-delivery-app-card]');
      if (card) {
        var badge = card.querySelector('[data-delivery-app-status-badge]');
        if (badge) {
          badge.textContent = 'Pending Review';
          badge.className = 'status warn';
          badge.removeAttribute('hidden');
        }
        var body = card.querySelector('[data-delivery-app-card-body]');
        if (body) {
          body.innerHTML = '';
          var box = document.createElement('div');
          box.className = 'delivery-app-status-box';
          var p = document.createElement('p');
          p.style.margin = '0 0 0.4rem';
          p.style.fontWeight = '600';
          p.textContent = 'Application #' + String(appId) + ' is currently pending System Administrator review.';
          var meta = document.createElement('div');
          meta.className = 'caption muted';
          meta.innerHTML = '<strong>Plate No.:</strong> <code></code>';
          meta.querySelector('code').textContent = String(plateVal || '').toUpperCase();
          box.appendChild(p);
          box.appendChild(meta);
          body.appendChild(box);
        }
      }

      var homeSlot = document.querySelector('[data-delivery-app-home-slot]');
      if (homeSlot) {
        homeSlot.innerHTML = '<a href="/profile#rider-application" class="status warn" style="text-decoration:none;">Delivery Application: Pending</a>';
      }

      var profileTopSlot = document.querySelector('[data-delivery-app-profile-top-slot]');
      if (profileTopSlot) {
        profileTopSlot.innerHTML = '<span class="status warn">Application Pending</span>';
      }

      var menuSlot = document.querySelector('[data-delivery-app-menu-slot]');
      if (menuSlot && menuSlot.parentNode) {
        var pendingItem = document.createElement('div');
        pendingItem.className = 'profile-dropdown-item muted';
        pendingItem.setAttribute('role', 'menuitem');
        pendingItem.setAttribute('aria-disabled', 'true');
        pendingItem.setAttribute('data-delivery-app-menu-slot', '');
        pendingItem.style.cursor = 'default';
        pendingItem.style.opacity = '0.72';
        pendingItem.innerHTML = '<svg class="dropdown-item-icon" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="10"></circle><polyline points="12 6 12 12 16 14"></polyline></svg><span>Delivery Application: Pending</span>';
        menuSlot.parentNode.replaceChild(pendingItem, menuSlot);
      }
    }

    function submitApplication(confirmBtn) {
      clearErrors(['license_photo', 'submit']);
      if (!capturedBlob) {
        setFieldError('license_photo', 'Please capture a live photo of your Driver\'s License first.');
        triggerConfirmShake(confirmBtn);
        return;
      }
      if (isSubmitting) return;
      isSubmitting = true;
      var origLabel = confirmBtn.textContent;
      confirmBtn.disabled = true;
      confirmBtn.textContent = 'Submitting…';

      var fd = new FormData();
      fd.append('csrf_token', csrfToken);
      fd.append('last_name', fields.last_name ? fields.last_name.value.trim() : '');
      fd.append('first_name', fields.first_name ? fields.first_name.value.trim() : '');
      fd.append('middle_name', fields.middle_name ? fields.middle_name.value.trim() : '');
      fd.append('phone_number', fields.phone_number ? fields.phone_number.value.trim() : '');
      var plateVal = fields.plate_number ? fields.plate_number.value.trim() : '';
      fd.append('plate_number', plateVal);
      fd.append('license_photo', capturedBlob, 'license.jpg');

      fetch(submitUrl, {
        method: 'POST',
        body: fd,
        headers: {
          'Accept': 'application/json',
          'X-Requested-With': 'XMLHttpRequest'
        },
        credentials: 'same-origin'
      }).then(function (res) {
        return res.json().catch(function () { return { ok: false, error: 'Unexpected server response.' }; }).then(function (data) {
          return { ok: res.ok && data && data.ok, data: data };
        });
      }).then(function (result) {
        isSubmitting = false;
        confirmBtn.disabled = false;
        confirmBtn.textContent = origLabel;

        if (!result.ok) {
          var errMsg = (result.data && result.data.error) ? result.data.error : 'Unable to submit your application. Please try again.';
          setFieldError('submit', errMsg);
          triggerConfirmShake(confirmBtn);
          return;
        }

        stopCameraStream();
        if (doneMsgEl && result.data && result.data.message) {
          doneMsgEl.textContent = result.data.message;
        }
        updatePageStatusToPending(result.data.application_id || '', plateVal);
        showPanel('done', 'forward');
      }).catch(function () {
        isSubmitting = false;
        confirmBtn.disabled = false;
        confirmBtn.textContent = origLabel;
        setFieldError('submit', 'Network error while submitting your application. Please try again.');
        triggerConfirmShake(confirmBtn);
      });
    }

    // Clear invalid state as user types
    Object.keys(fields).forEach(function (name) {
      var input = fields[name];
      if (!input) return;
      input.addEventListener('input', function () {
        if (input.classList.contains('is-invalid')) {
          setFieldError(name, '');
        }
      });
    });

    // Confirm buttons
    wizard.querySelectorAll('[data-da-confirm]').forEach(function (btn) {
      btn.addEventListener('click', function () {
        var step = btn.getAttribute('data-da-confirm');
        if (step === 'personal') {
          if (!validatePersonal()) {
            triggerConfirmShake(btn);
            return;
          }
          showPanel('plate', 'forward');
        } else if (step === 'plate') {
          if (!validatePlate()) {
            triggerConfirmShake(btn);
            return;
          }
          showPanel('license', 'forward');
        } else if (step === 'license') {
          submitApplication(btn);
        }
      });
    });

    // Back buttons (preserve all entered field values)
    wizard.querySelectorAll('[data-da-back]').forEach(function (btn) {
      btn.addEventListener('click', function () {
        var target = btn.getAttribute('data-da-back');
        if (target) {
          showPanel(target, 'back');
        }
      });
    });

    // Capture / Retake photo button
    if (captureBtn) {
      captureBtn.addEventListener('click', function () {
        if (capturedBlob) {
          if (capturedObjectUrl) {
            URL.revokeObjectURL(capturedObjectUrl);
            capturedObjectUrl = null;
          }
          capturedBlob = null;
          startCameraStream();
          return;
        }

        if (!videoEl || !mediaStream || videoEl.readyState < 2) {
          setFieldError('license_photo', 'Camera is not ready yet. Please wait a moment and try again.');
          return;
        }

        var w = videoEl.videoWidth || 1280;
        var h = videoEl.videoHeight || 720;
        var canvas = document.createElement('canvas');
        canvas.width = w;
        canvas.height = h;
        var ctx = canvas.getContext('2d');
        if (!ctx) {
          setFieldError('license_photo', 'Unable to capture frame from camera.');
          return;
        }
        ctx.drawImage(videoEl, 0, 0, w, h);
        canvas.toBlob(function (blob) {
          if (!blob) {
            setFieldError('license_photo', 'Failed to encode captured photo. Please try again.');
            return;
          }
          capturedBlob = blob;
          if (capturedObjectUrl) {
            URL.revokeObjectURL(capturedObjectUrl);
          }
          capturedObjectUrl = URL.createObjectURL(blob);
          stopCameraStream();
          setFieldError('license_photo', '');
          setFieldError('submit', '');
          if (videoEl) videoEl.setAttribute('hidden', '');
          if (snapshotEl) {
            snapshotEl.src = capturedObjectUrl;
            snapshotEl.removeAttribute('hidden');
          }
          captureBtn.textContent = 'Retake';
        }, 'image/jpeg', 0.9);
      });
    }

    if (retryCamBtn) {
      retryCamBtn.addEventListener('click', function () {
        startCameraStream();
      });
    }

    // Always clean up camera tracks whenever modal closes (button, Escape, backdrop)
    dlg.addEventListener('close', function () {
      stopCameraStream();
    });
    dlg.addEventListener('cancel', function () {
      stopCameraStream();
    });

    // Reset to Part 1 when opened from a trigger button & close profile dropdown if open
    document.addEventListener('click', function (ev) {
      var trigger = ev.target && ev.target.closest ? ev.target.closest('[data-delivery-app-trigger]') : null;
      if (!trigger) return;
      var dropdown = document.getElementById('admin-profile-dropdown');
      var toggleBtn = document.getElementById('admin-profile-toggle');
      if (dropdown && !dropdown.hasAttribute('hidden')) {
        dropdown.setAttribute('hidden', '');
        if (toggleBtn) toggleBtn.setAttribute('aria-expanded', 'false');
      }
      if (currentPanel === 'done') {
        showPanel('personal', '');
      } else {
        showPanel('personal', '');
      }
    });
  })();

  // ---- System Admin Rider License Viewer Modal ----------------------------
  (function initSysAdminLicenseViewer() {
    var dlg = document.getElementById('sa-license-viewer-modal');
    if (!dlg) return;
    var imgEl = dlg.querySelector('[data-sa-license-img]');
    var nameEl = dlg.querySelector('[data-sa-license-applicant]');
    var plateEl = dlg.querySelector('[data-sa-license-plate]');
    var phoneEl = dlg.querySelector('[data-sa-license-phone]');
    var dateEl = dlg.querySelector('[data-sa-license-date]');

    document.addEventListener('click', function (ev) {
      var btn = ev.target && ev.target.closest ? ev.target.closest('[data-sa-view-license]') : null;
      if (!btn) return;
      var url = btn.getAttribute('data-license-url') || '';
      if (nameEl) nameEl.textContent = btn.getAttribute('data-applicant-name') || 'Applicant';
      if (plateEl) plateEl.textContent = btn.getAttribute('data-plate-number') || '—';
      if (phoneEl) phoneEl.textContent = btn.getAttribute('data-phone-number') || '—';
      if (dateEl) dateEl.textContent = btn.getAttribute('data-submitted-at') || '—';
      if (imgEl) {
        imgEl.src = url;
      }
    });

    dlg.addEventListener('close', function () {
      if (imgEl) imgEl.removeAttribute('src');
    });
  })();
})();
