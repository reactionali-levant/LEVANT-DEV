/**
 * Levant OPS — sign-in accessibility assist.
 *
 * For an employee with limited hand mobility, this trims the manual steps of a
 * Starlink sign-in. It does NOT sign in for anyone:
 *
 *   1. The person (or a browser-control tool) fills email + password and
 *      presses «Sign In» THEMSELVES. This script never presses it.
 *   2. This script notices that submission of the real login form (a form with
 *      a visible password field), from a trusted user gesture, and starts a
 *      3-second timer from that moment.
 *   3. When the OTP step appears AND the timer has elapsed, it asks the
 *      background worker for the verification code — through the SAME paired,
 *      per-person, server-authorised channel the code button uses
 *      (`fetchCode`), with a freshness window measured from the submission.
 *   4. It only types a code the SERVER proved belongs to this attempt (the
 *      response must echo the exact window it was asked for). A code from an
 *      earlier attempt is never typed.
 *   5. It fills the OTP field(s) locally and stops. The person reviews the
 *      code and presses «Verify / Confirm» themselves — the extension never
 *      submits a form with side effects.
 *   6. If the page shows a human challenge (captcha), it stops and says so. It
 *      never bypasses a security step Starlink enforces.
 *   7. If the email is slow, it retries a bounded number of times rather than
 *      calling the first delay a failure.
 *
 * Off by default. Enabled per browser from the options page
 * (`chrome.storage.local.signInAssistEnabled`); every other employee's
 * behaviour is unchanged. The code and the password are never logged.
 */
(() => {
  'use strict';

  const SIX_DIGIT = /^\d{6}$/;
  // Mirror of LatestCodeRequest::MAX_FRESH_WITHIN_SECONDS. The server is still
  // authoritative; this only keeps the client from asking for more.
  const MAX_FRESH_WITHIN_SECONDS = 900;

  // Retrying cannot change these, so the assist stops and reports them.
  const TERMINAL_STATUSES = new Set([
    'invalid_input', 'unauthorized', 'forbidden', 'not_configured',
    'permission_required', 'token_expired', 'reconnect_required',
  ]);

  /*
   * Pure decision core — no DOM, no chrome. Exercised directly by
   * tests/js/signInAssistContract.test.ts; the DOM wiring below is the only
   * part that cannot be.
   */
  const core = {
    MAX_FRESH_WITHIN_SECONDS,

    /**
     * Seconds elapsed since the login form was submitted, clamped to the
     * server's accepted [1, 900]. The server computes `notBefore = now - this`,
     * so the window's START stays pinned at the submission moment: a code that
     * arrived before the person pressed Sign In — a previous attempt's — falls
     * outside it and is never returned.
     *
     * FLOOR, not ceil: flooring guarantees `freshWithin <= elapsed`, so
     * `notBefore = now - freshWithin >= submittedAt`. The server's own `now()`
     * is later still (request latency), pushing notBefore even further past the
     * submission — never before it. Ceiling would have widened the window
     * BACKWARDS by up to a second plus latency, which is exactly how a prior
     * attempt's code could have slipped in. We only ever fetch after the 3s
     * wait, so elapsed is always >= 3 and flooring never starves a real code.
     */
    freshWindowSeconds(submittedAtMs, nowMs) {
      const elapsed = Math.floor((nowMs - submittedAtMs) / 1000);
      if (!Number.isFinite(elapsed)) return 1;
      return Math.max(1, Math.min(MAX_FRESH_WITHIN_SECONDS, elapsed));
    },

    /**
     * The fetch may begin only once the OTP step is on screen AND at least the
     * delay has passed since the submission — measured from the Sign In press,
     * not from when the OTP page appeared. Pure so the timing is testable.
     */
    readyToFetch(submittedAtMs, nowMs, delayMs, otpPresent) {
      if (!otpPresent) return false;
      if (!Number.isFinite(submittedAtMs)) return false;
      return (nowMs - submittedAtMs) >= delayMs;
    },

    /**
     * A response may be typed into Starlink ONLY when it is a success, a
     * six-digit code, AND the server echoed back the EXACT window it was asked
     * for — proof the server read the window and filtered by arrival time. An
     * older server that ignored the parameter (echo null/absent) or any
     * mismatch is refused: the code might belong to an earlier attempt.
     */
    isUsableCodeResponse(response, sentWindow) {
      if (!response || response.success !== true) return false;
      if (typeof response.code !== 'string' || !SIX_DIGIT.test(response.code)) return false;
      return Number.isInteger(sentWindow) && response.freshWithinSeconds === sentWindow;
    },

    /**
     * The server returned a code, but not one we can prove is this attempt's
     * (the echo did not match). Distinct from a transient miss: retrying will
     * not make an old server start echoing, so the assist stops and asks the
     * person to fetch the code manually rather than typing an unverified one.
     */
    isUnverifiableCode(response, sentWindow) {
      if (!response || response.success !== true) return false;
      if (typeof response.code !== 'string' || !SIX_DIGIT.test(response.code)) return false;
      return response.freshWithinSeconds !== sentWindow;
    },

    /** Only "the email may not have arrived yet" is worth waiting on. */
    shouldRetry(status) {
      return status === 'not_found' || status === 'empty';
    },

    isTerminal(status) {
      return TERMINAL_STATUSES.has(status);
    },

    /**
     * How a six-digit code maps onto the OTP field(s). `single` → the one
     * value; `segments` → one digit per box, but ONLY when the box count
     * matches the code length exactly — never a partial or misaligned fill.
     * Returns null when the code or the field cannot be filled safely.
     */
    planOtpFill(code, field) {
      if (typeof code !== 'string' || !SIX_DIGIT.test(code)) return null;
      if (!field || typeof field.kind !== 'string') return null;
      if (field.kind === 'single') return [code];
      if (field.kind === 'segments') {
        return field.count === code.length ? code.split('') : null;
      }
      return null;
    },
  };

  globalThis.SIGN_IN_ASSIST = { core };

  // ---- DOM install (browser only) -----------------------------------------
  // In Node (the contract test) there is no document: the pure core above is
  // all that loads, and nothing below runs.
  if (typeof document === 'undefined' || !document.documentElement) return;
  if (window.__levantSignInAssistLoaded) return;
  window.__levantSignInAssistLoaded = true;

  const S = globalThis.EXT_STRINGS || {};

  const SETTING_KEY = 'signInAssistEnabled';
  const SUBMIT_DELAY_MS = 3000;       // step 2: timer from the submission
  const SUBMIT_DEDUPE_MS = 4000;      // collapse click + submit + Enter into one
  const OTP_PAGE_WAIT_MS = 45000;     // give up arming if the OTP step never shows
  const ARM_POLL_MS = 300;
  const MAX_ATTEMPTS = 4;             // bounded retry for a slow email
  const ATTEMPT_GAP_MS = 3000;
  const OVERALL_FETCH_MS = 24000;
  const INFO_HIDE_MS = 9000;

  // The pending attempt (its timestamp and email) lives in the background
  // worker, keyed by this tab, so it SURVIVES the full-page navigation from the
  // password step to the OTP step. These locals only track what THIS
  // content-script instance is currently handling, to avoid double work within
  // one document; a navigation replaces the instance and it re-reads the worker.
  let enabled = false;
  let activeSubmittedAt = null; // the submission timestamp this instance is on
  let activeEmail = null;
  let arming = false;           // an arm loop is running
  let fetching = false;         // the fetch loop has started (runs once)
  let armTimer = null;
  let hideTimer = null;
  let noteTimer = null;

  // -- background worker: the per-tab pending attempt (never a password/OTP) --

  async function send(message) {
    try {
      return await chrome.runtime.sendMessage(message);
    } catch {
      return null;
    }
  }

  function markSubmission(at, email) {
    return send({ type: 'assistMarkSubmission', submittedAt: at, email: email || null });
  }

  function noteEmail(email) {
    return send({ type: 'assistNoteEmail', email });
  }

  async function getAttempt() {
    const r = await send({ type: 'assistGetAttempt' });
    return r && r.attempt ? r.attempt : null;
  }

  function clearAttempt() {
    return send({ type: 'assistClearAttempt' });
  }

  /** content.js's stored detected email — a last-resort fallback for the account. */
  async function askDetectedEmail() {
    const r = await send({ type: 'getDetectedEmail' });
    return r && typeof r.email === 'string' ? r.email : null;
  }

  // -- tiny DOM helpers (kept local so this module is self-contained) --------

  function isVisible(el) {
    if (!el) return false;
    const rect = el.getBoundingClientRect();
    if (rect.width === 0 && rect.height === 0) return false;
    const style = window.getComputedStyle(el);
    return style.visibility !== 'hidden' && style.display !== 'none';
  }

  /**
   * React-friendly value setter: the native prototype setter writes through to
   * the DOM AND trips React's change tracking, so a controlled input and its
   * Verify button see the value. A plain `input.value =` would not. (Same
   * technique as the forgot-password auto-fill in content.js.)
   */
  function setReactInputValue(input, value) {
    const desc = Object.getOwnPropertyDescriptor(window.HTMLInputElement.prototype, 'value');
    if (desc && typeof desc.set === 'function') {
      desc.set.call(input, value);
    } else {
      input.value = value;
    }
    input.dispatchEvent(new Event('input', { bubbles: true }));
    input.dispatchEvent(new Event('change', { bubbles: true }));
  }

  function onAuthFlow() {
    return location.pathname.toLowerCase().startsWith('/auth/');
  }

  function looksLike2FA() {
    const path = location.pathname.toLowerCase();
    if (/(verify|verification|2fa|otp|mfa|code)/.test(path)) return true;
    return findOtpField() !== null;
  }

  function hasVisiblePassword(root) {
    const scope = root && typeof root.querySelector === 'function' ? root : document;
    const pw = scope.querySelector('input[type="password"]');
    return pw !== null && isVisible(pw);
  }

  const EMAIL_REGEX = /^[a-z0-9._\-+]+@[a-z0-9.\-]+\.[a-z]{2,}$/i;

  /** The email typed into the login form, if one is on the page. */
  function currentLoginEmail(root) {
    const scope = root && typeof root.querySelectorAll === 'function' ? root : document;
    const candidates = [
      ...scope.querySelectorAll('input[type="email"]'),
      ...scope.querySelectorAll('input[name*="email" i]'),
      ...scope.querySelectorAll('input[id*="email" i]'),
      ...scope.querySelectorAll('input[autocomplete*="username" i]'),
      ...scope.querySelectorAll('input[type="text"]'),
    ];
    for (const el of candidates) {
      const v = (el && typeof el.value === 'string') ? el.value.trim().toLowerCase() : '';
      if (v && EMAIL_REGEX.test(v) && isVisible(el)) return v;
    }
    return null;
  }

  /** A human-verification widget on the page — captcha and friends. */
  function detectChallenge() {
    const selectors = [
      'iframe[src*="recaptcha"]', 'iframe[src*="hcaptcha"]', 'iframe[src*="turnstile"]',
      'iframe[src*="challenges.cloudflare"]', 'iframe[title*="captcha" i]',
      '.g-recaptcha', '.h-captcha', '.cf-turnstile', '[data-sitekey]',
    ];
    for (const el of document.querySelectorAll(selectors.join(','))) {
      if (isVisible(el)) return true;
    }
    return false;
  }

  /**
   * The OTP field, classified so the pure planner can decide how to fill it.
   * Segmented boxes (one char each) are the usual Starlink 2FA shape; a single
   * numeric/one-time-code input is the fallback.
   */
  function findOtpField() {
    const segments = [...document.querySelectorAll('input[maxlength="1"]')].filter(isVisible);
    if (segments.length >= 4) {
      return { kind: 'segments', count: segments.length, inputs: segments };
    }
    const singleSelectors = [
      'input[autocomplete="one-time-code"]',
      'input[name*="otp" i]', 'input[id*="otp" i]',
      'input[name*="code" i]', 'input[id*="code" i]',
      'input[name*="verification" i]', 'input[id*="verification" i]',
      'input[inputmode="numeric"]', 'input[type="tel"]',
    ];
    for (const sel of singleSelectors) {
      const el = document.querySelector(sel);
      if (el && isVisible(el)) return { kind: 'single', count: 1, inputs: [el] };
    }
    return null;
  }

  /** Fill the OTP field(s) from the code. Returns true on a complete fill. Never submits. */
  function fillOtp(code) {
    const field = findOtpField();
    if (!field) return false;
    const values = core.planOtpFill(code, { kind: field.kind, count: field.count });
    if (!values || values.length !== field.inputs.length) return false;
    for (let i = 0; i < field.inputs.length; i++) {
      field.inputs[i].focus();
      setReactInputValue(field.inputs[i], values[i]);
    }
    // Leave focus on the last box so the person can review and press Verify.
    field.inputs[field.inputs.length - 1].focus();
    return true;
  }

  // -- status chip (its own small surface; never shows the code) -------------

  function showStatus(text, kind) {
    let chip = document.getElementById('smh-assist');
    if (!chip) {
      chip = document.createElement('div');
      chip.id = 'smh-assist';
      chip.setAttribute('dir', 'rtl');
      chip.setAttribute('role', 'status');
      chip.setAttribute('aria-live', 'polite');
      document.body.appendChild(chip);
    }
    chip.className = `smh-assist smh-assist-${kind || 'info'}`;
    chip.textContent = text;
    if (hideTimer) { clearTimeout(hideTimer); hideTimer = null; }
    // Errors and warnings stay; routine progress fades on its own.
    if (kind === 'info' || kind === 'success') {
      hideTimer = setTimeout(hideStatus, INFO_HIDE_MS);
    }
  }

  function hideStatus() {
    const chip = document.getElementById('smh-assist');
    if (chip && chip.parentNode) chip.parentNode.removeChild(chip);
  }

  // -- cycle -----------------------------------------------------------------

  function resetLocal() {
    if (armTimer) { clearTimeout(armTimer); armTimer = null; }
    arming = false;
    fetching = false;
    activeSubmittedAt = null;
    activeEmail = null;
  }

  /** End the attempt everywhere: this instance AND the worker's record. */
  function endAttempt() {
    resetLocal();
    void clearAttempt();
  }

  /** A trusted Sign In was observed. Record it in the worker, then arm. */
  function onSubmissionDetected(email) {
    if (!enabled || !onAuthFlow()) return;
    const now = Date.now();
    // Collapse the click/submit/Enter burst, and ignore a repeat while already
    // handling an attempt, into ONE submission.
    if (activeSubmittedAt !== null && now - activeSubmittedAt < SUBMIT_DEDUPE_MS) return;

    activeSubmittedAt = now;
    activeEmail = email || activeEmail || null;
    void markSubmission(now, email || null);
    showStatus(S.assist_waiting || 'بانتظار صفحة رمز التحقق…', 'info');
    beginArming(now, activeEmail);
  }

  /**
   * Wait for BOTH: the OTP step on screen, and the delay elapsed since the
   * submission (measured from the Sign In press — `startedAt` — not from the
   * OTP page). Reached either from a fresh submission in this document, or from
   * resuming the worker's record after a navigation.
   */
  function beginArming(startedAt, email) {
    if ((arming || fetching) && activeSubmittedAt === startedAt) return; // already on it
    if (armTimer) { clearTimeout(armTimer); armTimer = null; }
    arming = true;
    activeSubmittedAt = startedAt;
    activeEmail = email || activeEmail || null;
    const giveUpAt = startedAt + OTP_PAGE_WAIT_MS;
    const tick = () => {
      armTimer = null;
      if (!enabled || activeSubmittedAt !== startedAt) return; // superseded or disabled
      const now = Date.now();
      if (now >= giveUpAt) { endAttempt(); hideStatus(); return; } // OTP step never showed
      if (core.readyToFetch(startedAt, now, SUBMIT_DELAY_MS, looksLike2FA())) {
        arming = false;
        void runCycle(startedAt);
        return;
      }
      armTimer = setTimeout(tick, ARM_POLL_MS);
    };
    tick();
  }

  async function fetchOnce(windowSeconds) {
    return (await send({
      type: 'fetchCode',
      aliasOrEmail: activeEmail,
      freshWithinSeconds: windowSeconds,
    })) || { success: false, status: 'ext_error' };
  }

  function terminalMessageFor(status) {
    switch (status) {
      case 'forbidden':
        return S.assist_forbidden || S.err_forbidden_account || 'ليست لديك صلاحية على هذا الحساب.';
      case 'not_configured':
      case 'permission_required':
        return S.assist_not_configured || 'افتح إعدادات الإضافة وأكمل الإقران.';
      case 'token_expired':
      case 'reconnect_required':
        return S.assist_reconnect || 'يلزم إعادة إقران الإضافة من الإعدادات.';
      default:
        return S.assist_error || 'تعذّر إكمال مساعدة الدخول. حاول يدوياً.';
    }
  }

  /** Runs once per cycle: a bounded fetch-and-fill loop for the current attempt. */
  async function runCycle(startedAt) {
    if (fetching || activeSubmittedAt !== startedAt) return;
    fetching = true;
    showStatus(S.assist_fetching || 'جاري جلب رمز تسجيل الدخول…', 'info');

    // Resolve the account's email: the submission's own email, else the one
    // stage 1 noted (the password step hides the field), else content.js's
    // detected email. Without one we cannot name the account, so we stop rather
    // than guess — and we never reuse an email from an unrelated attempt.
    if (!activeEmail) {
      const attempt = await getAttempt();
      activeEmail = (attempt && attempt.email) || await askDetectedEmail();
    }
    if (activeSubmittedAt !== startedAt) return;
    if (!activeEmail) {
      showStatus(S.assist_error || 'تعذّر إكمال مساعدة الدخول. حاول يدوياً.', 'error');
      endAttempt();
      return;
    }

    // Account identity must not be ambiguous: if the page shows an email that
    // is NOT the attempt's, abort rather than fetch for the wrong account.
    const pageEmail = currentLoginEmail();
    if (pageEmail && pageEmail !== activeEmail) {
      showStatus(S.assist_error || 'تعذّر إكمال مساعدة الدخول. حاول يدوياً.', 'error');
      endAttempt();
      return;
    }

    const deadline = Date.now() + OVERALL_FETCH_MS;
    for (let attempt = 1; attempt <= MAX_ATTEMPTS; attempt++) {
      if (activeSubmittedAt !== startedAt) return; // a newer attempt or a reset superseded us

      // Never fill while a human challenge is on screen, and never try to get
      // past it — stop and hand control back.
      if (detectChallenge()) {
        showStatus(S.assist_challenge || 'توقّفت المساعدة: الصفحة تطلب تحققاً بشرياً. أكمل بنفسك.', 'warn');
        endAttempt();
        return;
      }

      const windowSeconds = core.freshWindowSeconds(startedAt, Date.now());
      const response = await fetchOnce(windowSeconds);
      if (activeSubmittedAt !== startedAt) return;

      if (core.isUsableCodeResponse(response, windowSeconds)) {
        const filled = fillOtp(response.code);
        showStatus(
          filled
            ? (S.assist_filled || 'تم إدخال رمز التحقق. راجعه واضغط تأكيد بنفسك.')
            : (S.assist_cannot_fill || 'تعذّر إدخال الرمز في هذه الصفحة. انسخه يدوياً.'),
          filled ? 'success' : 'warn',
        );
        endAttempt();
        return;
      }

      // A code we cannot prove is this attempt's: do not type it.
      if (core.isUnverifiableCode(response, windowSeconds)) {
        showStatus(S.assist_unverifiable || 'تعذّر التأكد أن الرمز يخص هذا الدخول. اطلب الرمز يدوياً.', 'warn');
        endAttempt();
        return;
      }

      const status = response && typeof response.status === 'string' ? response.status : 'unknown';
      if (core.isTerminal(status)) {
        showStatus(terminalMessageFor(status), 'error');
        endAttempt();
        return;
      }

      // Transient (the email may not have arrived, or a timeout/network blip):
      // wait and try again while attempts and budget remain.
      const last = attempt === MAX_ATTEMPTS;
      if (last || Date.now() + ATTEMPT_GAP_MS >= deadline) break;
      await sleep(ATTEMPT_GAP_MS);
    }

    if (activeSubmittedAt === startedAt) {
      showStatus(S.assist_not_arrived || 'لم يصل رمز تسجيل الدخول في الوقت المتاح. اطلبه يدوياً.', 'warn');
      endAttempt();
    }
  }

  function sleep(ms) {
    return new Promise((resolve) => setTimeout(resolve, ms));
  }

  // -- email noting (stage 1) ------------------------------------------------
  //
  // Starlink asks for the email first (stage 1), the password second (stage 2),
  // and HIDES the email field on stage 2. So we remember the email per tab as
  // it is seen, and the submission at stage 2 uses it even though the field is
  // gone. Debounced; only a valid, visible email on the auth flow is noted.

  function noteEmailIfVisible() {
    if (!enabled || !onAuthFlow()) return;
    const email = currentLoginEmail();
    if (email) {
      activeEmail = activeEmail || email;
      void noteEmail(email);
    }
  }

  function scheduleNote() {
    if (noteTimer) return;
    noteTimer = setTimeout(() => { noteTimer = null; noteEmailIfVisible(); }, 250);
  }

  // -- submission detection (trusted gestures only; never synthesised) -------
  //
  // The real Sign In is detected even when the email field is no longer on the
  // page (stage 2): the account comes from the noted email, not from a field
  // that must be visible here. The extension NEVER clicks Sign In itself — it
  // only observes a gesture the person or Hermes performed (e.isTrusted).

  function handleSubmit(e) {
    if (!enabled || !e.isTrusted) return;
    const form = e.target;
    if (form && hasVisiblePassword(form)) {
      onSubmissionDetected(currentLoginEmail(form) || currentLoginEmail());
    }
  }

  const SUBMITISH_TEXT = /(sign\s*in|log\s*in|continue|submit|تسجيل|دخول|متابعة)/i;

  function isSubmitish(el) {
    if (!el) return false;
    const node = el.closest('button, [type="submit"], [role="button"], a');
    if (!node) return false;
    if (node.type === 'submit') return true;
    const text = (node.textContent || node.value || node.getAttribute('aria-label') || '').trim();
    return SUBMITISH_TEXT.test(text);
  }

  function handleClick(e) {
    if (!enabled || !e.isTrusted || !onAuthFlow()) return;
    if (!isSubmitish(e.target)) return;
    // Flush the email NOW, before any navigation this click triggers — stage 1
    // «Continue» is where the field is still on screen.
    noteEmailIfVisible();
    // A submission is the STAGE 2 press: a visible password and a Sign In
    // control. The email field is gone by then, so it is not required here.
    if (!hasVisiblePassword()) return;
    onSubmissionDetected(currentLoginEmail());
  }

  function handleKeydown(e) {
    if (!enabled || !e.isTrusted || e.key !== 'Enter' || !onAuthFlow()) return;
    const t = e.target;
    const inField = t && (t.type === 'password' || t.type === 'email' || t.type === 'text');
    if (!inField) return;
    noteEmailIfVisible(); // flush stage-1 email before Enter navigates
    if (!hasVisiblePassword()) return;
    onSubmissionDetected(currentLoginEmail());
  }

  document.addEventListener('submit', handleSubmit, true);
  document.addEventListener('click', handleClick, true);
  document.addEventListener('keydown', handleKeydown, true);
  // Note the email as it is typed/selected on stage 1.
  document.addEventListener('input', scheduleNote, true);
  document.addEventListener('change', scheduleNote, true);
  document.addEventListener('blur', scheduleNote, true);

  // -- resume after a navigation ---------------------------------------------
  //
  // The OTP step may arrive by a full-page reload, which replaces this script.
  // On load we ask the worker whether this tab has a pending submission and, if
  // so, arm from its ORIGINAL timestamp — the 3s is still measured from the
  // Sign In press, not from now.

  async function resumeIfPending() {
    if (!enabled || !onAuthFlow()) return;
    const attempt = await getAttempt();
    if (!enabled || !attempt || !attempt.hasSubmission || !Number.isFinite(attempt.submittedAt)) return;
    activeEmail = attempt.email || activeEmail || null;
    beginArming(attempt.submittedAt, attempt.email);
  }

  // -- settings (read now, follow live changes) ------------------------------

  function applyEnabled(value) {
    const next = value === true;
    if (next === enabled) return;
    enabled = next;
    if (!enabled) {
      // Turned off mid-session: drop this attempt entirely, locally and in the
      // worker, so nothing resumes later.
      endAttempt();
      hideStatus();
      return;
    }
    // Turned on (or the initial read): pick up a stage-1 email and any pending
    // submission for this tab.
    noteEmailIfVisible();
    void resumeIfPending();
  }

  try {
    chrome.storage.local.get(SETTING_KEY).then((data) => {
      applyEnabled(data && data[SETTING_KEY] === true);
    }).catch(() => { /* default off */ });

    chrome.storage.onChanged.addListener((changes, area) => {
      if (area === 'local' && changes[SETTING_KEY]) {
        applyEnabled(changes[SETTING_KEY].newValue === true);
      }
    });
  } catch { /* storage unavailable: stays off */ }
})();
