/**
 * Levant OPS — codes content script.
 *
 * Runs only on starlink.com / www.starlink.com under /auth/*. It does
 * two things:
 *
 *   1. On any login-style page that contains an email input, observe
 *      that input and remember the latest valid email value. Storage
 *      is the extension session store (chrome.storage.session via
 *      background) so passwords or codes are never persisted to disk.
 *
 *   2. On any page that looks like a 2FA / verification step, inject
 *      a small floating button. Clicking it asks the background worker
 *      to call the backend, then either copies the code to the
 *      clipboard or shows a manual-copy fallback.
 *
 * UX notes (May 2026):
 *   - The main button reverts to the idle "احصل على الرمز" label after
 *     a brief success/failure flash so the user can fetch a fresh code
 *     without refreshing the page. The codebox stays visible with the
 *     last code + a copy button as a safety net.
 *
 * Safety:
 *   - All UI is built with createElement + textContent. No innerHTML.
 *   - The script never auto-submits the 2FA form.
 *   - All user-visible strings are Arabic.
 */

(() => {
  'use strict';

  if (window.__starlinkMailHelperLoaded) return;
  window.__starlinkMailHelperLoaded = true;

  const EMAIL_REGEX = /^[a-z0-9._\-+]+@[a-z0-9.\-]+\.[a-z]{2,}$/i;
  const SIX_DIGIT_REGEX = /^\d{6}$/;

  // How long the success/failure label sticks before reverting to idle.
  const FLASH_MS = 1800;

  // -- Email detection -------------------------------------------------------

  function findEmailInDom() {
    const candidates = [
      ...document.querySelectorAll('input[type="email"]'),
      ...document.querySelectorAll('input[name*="email" i]'),
      ...document.querySelectorAll('input[id*="email" i]'),
      ...document.querySelectorAll('input[autocomplete*="email" i]'),
      ...document.querySelectorAll('input[name*="user" i]'),
      ...document.querySelectorAll('input[id*="user" i]'),
      ...document.querySelectorAll('input[autocomplete*="username" i]'),
      ...document.querySelectorAll('input[type="text"]'),
    ];

    for (const el of candidates) {
      const v = (el && typeof el.value === 'string') ? el.value.trim().toLowerCase() : '';
      if (v && EMAIL_REGEX.test(v) && isVisible(el)) return v;
    }
    return null;
  }

  function isVisible(el) {
    if (!el) return false;
    const rect = el.getBoundingClientRect();
    if (rect.width === 0 && rect.height === 0) return false;
    const style = window.getComputedStyle(el);
    return style.visibility !== 'hidden' && style.display !== 'none';
  }

  function pushDetectedEmail(email) {
    if (!email || !EMAIL_REGEX.test(email)) return;
    chrome.runtime.sendMessage({ type: 'setDetectedEmail', email }).catch(() => { /* best-effort */ });
  }

  function watchEmailInputs() {
    const handler = (e) => {
      const target = e && e.target;
      if (target && typeof target.value === 'string') {
        const v = target.value.trim().toLowerCase();
        if (EMAIL_REGEX.test(v)) pushDetectedEmail(v);
      }
    };
    document.addEventListener('input', handler, true);
    document.addEventListener('change', handler, true);
    document.addEventListener('blur', handler, true);

    const initial = findEmailInDom();
    if (initial) pushDetectedEmail(initial);
  }

  // -- 2FA / verification detection ----------------------------------------

  function looksLike2FA() {
    const path = location.pathname.toLowerCase();
    if (/(verify|verification|2fa|otp|mfa|code)/.test(path)) return true;

    const codeyInputs = document.querySelectorAll([
      'input[autocomplete="one-time-code"]',
      'input[inputmode="numeric"]',
      'input[type="tel"]',
      'input[name*="code" i]',
      'input[id*="code" i]',
      'input[name*="otp" i]',
      'input[id*="otp" i]',
      'input[name*="verification" i]',
      'input[id*="verification" i]',
    ].join(','));
    for (const el of codeyInputs) {
      if (isVisible(el)) return true;
    }

    const oneCharInputs = document.querySelectorAll('input[maxlength="1"]');
    if (oneCharInputs.length >= 4) return true;

    return false;
  }

  /** True on a login-like page: path hints + a visible password field. */
  function looksLikeLogin() {
    const path = location.pathname.toLowerCase();
    if (/(login|sign-?in|forgot-password|set-password)/.test(path)) return true;
    const pw = document.querySelector('input[type="password"]');
    return pw !== null && isVisible(pw);
  }

  /** True on the customer account area (/account/*). */
  function isAccountPage() {
    return /^\/account(\/|$)/i.test(location.pathname);
  }

  /**
   * Starlink's own Settings page and its sub-pages — /account/settings,
   * /account/settings/notifications, /account/settings/privacy, as the live
   * account showed them (2026-10-04). Never a guess at another path.
   */
  function isAccountSettingsPage() {
    return /^\/account\/settings(\/|$)/i.test(location.pathname);
  }

  /*
   * Where the code button belongs. Inside the account it is Settings ALONE:
   * that is where Starlink asks for a verification code (an email or a
   * password changed, a user added). On Home it sat at the top centre of
   * LEVANT's screen and covered its tabs, and on the line, billing and device
   * pages it covered Starlink's own. On the sign-in and verification pages
   * nothing changed: the route or the form says it belongs there.
   */
  function helperBelongsHere() {
    if (isAccountPage()) return isAccountSettingsPage();
    return looksLike2FA() || looksLikeLogin();
  }

  /* ---------------------------------------------------------------------
   * Logged-in email detection (for /account/* pages)
   * ---------------------------------------------------------------------
   * The login pages let us read the email from the form input. Inside
   * the account area there's no input — but Starlink's own backend has
   * an authenticated endpoint that returns the current user's email.
   * The content script runs on starlink.com so a same-origin GET with
   * cookies works without any CORS dance.
   *
   * We cache the result in-memory for the page's lifetime AND push it
   * into chrome.storage.session via the existing setDetectedEmail
   * channel, so the popup and the code button see the same value
   * everywhere.
   * --------------------------------------------------------------------- */

  let cachedAccountEmail = null;
  let detectAccountEmailInflight = null;

  function extractEmailFromObject(obj, depth = 0) {
    if (!obj || typeof obj !== 'object' || depth > 4) return null;
    if (typeof obj.email === 'string' && EMAIL_REGEX.test(obj.email.trim())) {
      return obj.email.trim().toLowerCase();
    }
    for (const k of Object.keys(obj)) {
      const v = obj[k];
      if (v && typeof v === 'object') {
        const found = extractEmailFromObject(v, depth + 1);
        if (found) return found;
      }
    }
    return null;
  }

  async function detectAccountEmail() {
    if (cachedAccountEmail) return cachedAccountEmail;
    if (detectAccountEmailInflight) return detectAccountEmailInflight;

    detectAccountEmailInflight = (async () => {
      try {
        // Bounded (0.13.1): every caller shares this one in-flight read, so a
        // request Starlink never answered froze all of them.
        const r = await fetch('https://starlink.com/api/auth-rp/auth/user', {
          method: 'GET',
          credentials: 'include',
          cache: 'no-store',
          headers: { Accept: 'application/json' },
          signal: AbortSignal.timeout(10000),
        });
        if (!r.ok) return null;
        const j = await r.json().catch(() => null);
        const email = extractEmailFromObject(j);
        if (email) {
          cachedAccountEmail = email;
          // Push into the existing detected-email channel so the popup
          // and the code button can pick it up immediately.
          try { await chrome.runtime.sendMessage({ type: 'setDetectedEmail', email }); }
          catch { /* ignore */ }
        }
        return email;
      } catch {
        return null;
      } finally {
        detectAccountEmailInflight = null;
      }
    })();

    return detectAccountEmailInflight;
  }

  // -- DOM helpers ---------------------------------------------------------

  function clearChildren(el) {
    if (!el) return;
    while (el.firstChild) el.removeChild(el.firstChild);
  }

  // -- Floating button & UI -------------------------------------------------

  let buttonHost = null;
  let resetTimer = null;
  let resetBtnTimer = null;
  const IDLE_LABEL       = EXT_STRINGS.get_code_idle;
  const RESET_IDLE_LABEL = EXT_STRINGS.reset_password_idle;

  /** Take the button away — this copy's, and one an orphaned copy of this script left behind. */
  function removeButton() {
    if (resetTimer) { clearTimeout(resetTimer); resetTimer = null; }
    if (resetBtnTimer) { clearTimeout(resetBtnTimer); resetBtnTimer = null; }
    if (buttonHost && buttonHost.parentNode) buttonHost.parentNode.removeChild(buttonHost);
    buttonHost = null;
    const stale = document.getElementById('smh-host');
    if (stale) stale.remove();
  }

  function injectButton() {
    if (buttonHost && document.body.contains(buttonHost)) return;
    // One host: a copy left by a reloaded extension is replaced, never doubled.
    const stale = document.getElementById('smh-host');
    if (stale) stale.remove();

    buttonHost = document.createElement('div');
    buttonHost.id = 'smh-host';
    buttonHost.setAttribute('dir', 'rtl');
    buttonHost.setAttribute('role', 'region');
    buttonHost.setAttribute('aria-label', EXT_STRINGS.region_label);
    // Inside the account (Settings only) the page's own floating controls
    // hold the bottom corner; the CSS class parks this at the top centre.
    if (isAccountPage()) {
      buttonHost.classList.add('smh-host--top');
    }

    // Code-fetch button — primary action, shown on every /auth/* page so
    // the user always has it within reach. Useful even on the login page
    // when a 2FA tab was closed.
    const btn = document.createElement('button');
    btn.type = 'button';
    btn.id = 'smh-button';
    btn.className = 'smh-btn smh-state-idle';
    btn.textContent = IDLE_LABEL;
    btn.addEventListener('click', (e) => { if (e.isTrusted) void actions.invoke('auth.fetchCode', { source: 'button' }); });

    // Password-reset button — secondary action. Click flow:
    //   1. Open /auth/forgot-password in a new tab so the user submits
    //      the form (captcha solves itself there).
    //   2. Poll our backend for the resulting reset email.
    //   3. Copy the set-password URL to the clipboard.
    const resetBtn = document.createElement('button');
    resetBtn.type = 'button';
    resetBtn.id = 'smh-reset-button';
    resetBtn.className = 'smh-btn smh-btn-secondary smh-state-idle';
    resetBtn.textContent = RESET_IDLE_LABEL;
    resetBtn.addEventListener('click', (e) => { if (e.isTrusted) void actions.invoke('auth.resetPassword', { source: 'button' }); });

    const codeBox = document.createElement('div');
    codeBox.id = 'smh-codebox';
    codeBox.className = 'smh-codebox smh-hidden';
    codeBox.setAttribute('aria-live', 'polite');

    buttonHost.appendChild(btn);
    buttonHost.appendChild(resetBtn);
    buttonHost.appendChild(codeBox);
    document.body.appendChild(buttonHost);
  }

  /** Set button visual state. `disabled` is forced on busy only. */
  function setButtonState(state, label) {
    const btn = document.getElementById('smh-button');
    if (!btn) return;
    btn.classList.remove('smh-state-idle', 'smh-state-busy', 'smh-state-success', 'smh-state-warn', 'smh-state-error');
    btn.classList.add(`smh-state-${state}`);
    btn.textContent = label;
    btn.disabled = (state === 'busy');
  }

  /** Schedule a revert to the idle label after FLASH_MS, cancelling any
   *  pending revert. The button stays clickable the whole time. */
  function scheduleReset() {
    if (resetTimer) clearTimeout(resetTimer);
    resetTimer = setTimeout(() => {
      setButtonState('idle', IDLE_LABEL);
      resetTimer = null;
    }, FLASH_MS);
  }

  function showCodeBox(code, copied) {
    const box = document.getElementById('smh-codebox');
    if (!box) return;
    box.classList.remove('smh-hidden');
    clearChildren(box);

    const label = document.createElement('span');
    label.className = 'smh-code-label';
    label.textContent = copied ? EXT_STRINGS.code_box_copied : EXT_STRINGS.code_box_label;

    const value = document.createElement('span');
    value.className = 'smh-code-value';
    value.textContent = code;

    const copyBtn = document.createElement('button');
    copyBtn.type = 'button';
    copyBtn.className = 'smh-copy';
    copyBtn.textContent = EXT_STRINGS.copy;
    copyBtn.addEventListener('click', async () => {
      const ok = await copyCode(code);
      copyBtn.textContent = ok ? EXT_STRINGS.copy_done : EXT_STRINGS.copy_failed;
      // Restore the label after a moment so a second copy can be attempted.
      setTimeout(() => { copyBtn.textContent = EXT_STRINGS.copy; }, 1200);
    });

    box.appendChild(label);
    box.appendChild(value);
    box.appendChild(copyBtn);
  }

  function showMessage(text, kind) {
    const box = document.getElementById('smh-codebox');
    if (!box) return;
    box.classList.remove('smh-hidden');
    clearChildren(box);
    const span = document.createElement('span');
    span.className = `smh-msg smh-msg-${kind || 'info'}`;
    span.textContent = text;
    box.appendChild(span);
  }

  // -- Manual entry modal ---------------------------------------------------

  /**
   * Modal that asks the user for an email or alias when none is visible
   * on the page. Validates client-side: the OK button stays inert and an
   * inline error stays visible until the input looks plausible. Cancel
   * resolves null; Escape too.
   *
   * Accepted shapes (kept loose; the backend validates more strictly):
   *   - email-ish:   anything containing "@" with at least one dot in
   *                  the right-hand side
   *   - alias:       letters / digits / dot / dash / underscore / plus,
   *                  2–60 chars (e.g. m600, bg-25)
   */
  function askForEmail() {
    return new Promise((resolve) => {
      const overlay = document.createElement('div');
      overlay.className = 'smh-overlay';

      const modal = document.createElement('div');
      modal.className = 'smh-modal';
      modal.setAttribute('dir', 'rtl');
      modal.setAttribute('role', 'dialog');
      modal.setAttribute('aria-modal', 'true');

      const title = document.createElement('h3');
      title.textContent = EXT_STRINGS.modal_title;

      const desc = document.createElement('p');
      desc.textContent = EXT_STRINGS.modal_desc;

      const input = document.createElement('input');
      input.type = 'text';
      input.autocomplete = 'off';
      input.spellcheck = false;
      input.className = 'smh-input';
      input.maxLength = 120;
      input.placeholder = 'user@example.com';

      // Inline error line — kept reserved (min-height) so the modal
      // doesn't visually jump when an error appears.
      const errMsg = document.createElement('div');
      errMsg.className = 'smh-modal-err';
      errMsg.style.color = '#b3261e';
      errMsg.style.fontSize = '12px';
      errMsg.style.marginTop = '-4px';
      errMsg.style.marginBottom = '8px';
      errMsg.style.minHeight = '16px';

      const actions = document.createElement('div');
      actions.className = 'smh-actions';

      const cancel = document.createElement('button');
      cancel.type = 'button';
      cancel.className = 'smh-btn smh-btn-secondary';
      cancel.textContent = EXT_STRINGS.modal_cancel;

      const ok = document.createElement('button');
      ok.type = 'button';
      ok.className = 'smh-btn';
      ok.textContent = EXT_STRINGS.modal_continue;

      const cleanup = (value) => {
        try { document.body.removeChild(overlay); } catch { /* noop */ }
        resolve(value);
      };

      const validateAndSubmit = () => {
        const v = (input.value || '').trim();
        if (v === '') {
          errMsg.textContent = EXT_STRINGS.modal_err_empty;
          return;
        }
        if (v.length > 120 || !/^[A-Za-z0-9._\-+@]+$/.test(v)) {
          errMsg.textContent = EXT_STRINGS.modal_err_chars;
          return;
        }
        // If it has "@", it should look like an email (something@something.tld).
        // If it doesn't have "@", treat as alias — keep loose.
        if (v.includes('@') && !/^[A-Za-z0-9._\-+]+@[A-Za-z0-9.\-]+\.[A-Za-z]{2,}$/.test(v)) {
          errMsg.textContent = EXT_STRINGS.modal_err_email_format;
          return;
        }
        cleanup(v);
      };

      cancel.addEventListener('click', () => cleanup(null));
      ok.addEventListener('click', validateAndSubmit);
      input.addEventListener('input', () => { errMsg.textContent = ''; });
      input.addEventListener('keydown', (e) => {
        if (e.key === 'Enter')  { e.preventDefault(); validateAndSubmit(); }
        if (e.key === 'Escape') { cleanup(null); }
      });

      actions.appendChild(cancel);
      actions.appendChild(ok);
      modal.appendChild(title);
      modal.appendChild(desc);
      modal.appendChild(input);
      modal.appendChild(errMsg);
      modal.appendChild(actions);
      overlay.appendChild(modal);
      document.body.appendChild(overlay);
      input.focus();
    });
  }

  // -- Click handler --------------------------------------------------------

  async function onGetCodeClicked() {
    if (resetTimer) { clearTimeout(resetTimer); resetTimer = null; }
    setButtonState('busy', EXT_STRINGS.searching);

    // Email source priority is page-specific:
    //
    //   On /account/* the verification code is always sent to the
    //   logged-in owner — never to whatever address is in a form
    //   input (Add-user / Change-email / Invite all show an email
    //   field that belongs to a DIFFERENT person, not the recipient
    //   of the code). So on those pages we ask the API for the
    //   owner's email and skip both session storage and the DOM
    //   scrape; if the API call fails we drop straight to the manual
    //   entry modal.
    //
    //   On /auth/* (login / 2FA / forgot-password) the form input IS
    //   the right address, so we keep the original priority:
    //     1. session-stored detected email
    //     2. visible input on the current page
    //     3. manual modal
    let aliasOrEmail = null;

    if (isAccountPage()) {
      aliasOrEmail = await detectAccountEmail();
    } else {
      try {
        const stored = await chrome.runtime.sendMessage({ type: 'getDetectedEmail' });
        if (stored && typeof stored.email === 'string') aliasOrEmail = stored.email;
      } catch { /* ignore */ }

      if (!aliasOrEmail) aliasOrEmail = findEmailInDom();
    }

    if (!aliasOrEmail) {
      const manual = await askForEmail();
      if (!manual) {
        setButtonState('idle', IDLE_LABEL);
        return;
      }
      aliasOrEmail = manual;
    }

    let response;
    try {
      response = await chrome.runtime.sendMessage({ type: 'fetchCode', aliasOrEmail });
    } catch {
      setButtonState('error', EXT_STRINGS.btn_error);
      showMessage(EXT_STRINGS.msg_ext_error_retry, 'error');
      scheduleReset();
      return;
    }

    if (response && response.success && SIX_DIGIT_REGEX.test(response.code || '')) {
      const copied = await copyCode(response.code);
      // Brief success flash, then revert so the user can fetch again.
      setButtonState('success', copied ? EXT_STRINGS.btn_success_copied : EXT_STRINGS.btn_success_manual);
      showCodeBox(response.code, copied);
      scheduleReset();
      return;
    }

    const status = response && response.status ? response.status : 'error';
    const fallback = (response && typeof response.message === 'string') ? response.message : EXT_STRINGS.generic_unexpected;
    const safeMessage = arabicMessageFor(status) || fallback;

    switch (status) {
      case 'not_found':
      case 'empty':
        setButtonState('warn', EXT_STRINGS.btn_not_arrived);
        showMessage(safeMessage, 'warn');
        break;
      case 'unauthorized':
      case 'forbidden':
      case 'not_configured':
      case 'permission_required':
        setButtonState('error', EXT_STRINGS.btn_permission_error);
        showMessage(safeMessage, 'error');
        break;
      case 'token_expired':
      case 'reconnect_required':
        setButtonState('error', EXT_STRINGS.btn_reconnect_required);
        showMessage(safeMessage, 'error');
        break;
      case 'rate_limited':
        setButtonState('warn', EXT_STRINGS.btn_too_many);
        showMessage(safeMessage, 'warn');
        break;
      case 'timeout':
      case 'network_error':
        setButtonState('warn', EXT_STRINGS.btn_try_again);
        showMessage(safeMessage, 'warn');
        break;
      default:
        setButtonState('error', EXT_STRINGS.btn_error);
        showMessage(safeMessage, 'error');
    }
    scheduleReset();
  }

  // -- Reset-password handler ----------------------------------------------

  /** State setter scoped to the reset button. */
  function setResetButtonState(state, label) {
    const b = document.getElementById('smh-reset-button');
    if (!b) return;
    b.classList.remove('smh-state-idle', 'smh-state-busy', 'smh-state-success', 'smh-state-warn', 'smh-state-error');
    b.classList.add(`smh-state-${state}`);
    b.textContent = label;
    b.disabled = (state === 'busy');
  }

  function scheduleResetBtnReset() {
    if (resetBtnTimer) clearTimeout(resetBtnTimer);
    resetBtnTimer = setTimeout(() => {
      setResetButtonState('idle', RESET_IDLE_LABEL);
      resetBtnTimer = null;
    }, FLASH_MS);
  }

  /** Show the reset link in the codebox with a manual copy button. */
  function showResetLinkBox(link, copied) {
    const box = document.getElementById('smh-codebox');
    if (!box) return;
    box.classList.remove('smh-hidden');
    clearChildren(box);

    const label = document.createElement('span');
    label.className = 'smh-code-label';
    label.textContent = copied ? EXT_STRINGS.link_box_copied : EXT_STRINGS.link_box_label;

    const value = document.createElement('a');
    value.className = 'smh-code-value';
    value.href = link;
    value.target = '_blank';
    value.rel = 'noopener noreferrer';
    value.textContent = link.length > 48 ? link.slice(0, 45) + '…' : link;
    value.style.fontSize = '12px';
    value.style.letterSpacing = '0';
    value.style.wordBreak = 'break-all';

    const copyBtn = document.createElement('button');
    copyBtn.type = 'button';
    copyBtn.className = 'smh-copy';
    copyBtn.textContent = EXT_STRINGS.copy;
    copyBtn.addEventListener('click', async () => {
      const ok = await copyText(link);
      copyBtn.textContent = ok ? EXT_STRINGS.copy_done : EXT_STRINGS.copy_failed;
      setTimeout(() => { copyBtn.textContent = EXT_STRINGS.copy; }, 1200);
    });

    box.appendChild(label);
    box.appendChild(value);
    box.appendChild(copyBtn);
  }

  /**
   * Two-stage reset flow, branched by the current page:
   *
   *   On any /auth/* page that ISN'T forgot-password:
   *     → open /auth/forgot-password in a new tab (auto-fills the email
   *       there). Don't poll. The user clicks Submit on that page,
   *       then clicks this same button again — but now they're on the
   *       reset page, so the second click goes through fetchLinkOnResetPage.
   *
   *   On /auth/forgot-password:
   *     → poll the backend for the reset email's link and copy it.
   *       Email is read from the page's input field first (most current —
   *       handles manual edits) and falls back to storage.session.
   *
   * The label stays the same on both pages (keeps the UI predictable);
   * the inline message tells the user what to do next.
   */
  async function onResetPasswordClicked() {
    if (resetBtnTimer) { clearTimeout(resetBtnTimer); resetBtnTimer = null; }
    if (isOnForgotPasswordPage()) {
      await fetchLinkOnResetPage();
    } else {
      await openResetTabFromOtherPage();
    }
  }

  /** First click — opens the reset page and auto-fills it. No polling.
   *
   *  Implementation note: we open the tab DIRECTLY from the click
   *  handler via window.open instead of round-tripping through the
   *  background service worker. In MV3 the SW goes dormant after
   *  inactivity, and the first chrome.runtime.sendMessage after a long
   *  idle can silently fail to wake it (no error surfaces, the call
   *  just resolves with no handler firing — the user sees the tip but
   *  the tab never opens). window.open works synchronously inside a
   *  user-gesture click handler, no SW involvement, no race.
   *
   *  The session-storage bridge for auto-fill is also written from
   *  here (content scripts have full access to chrome.storage.session)
   *  — again, no background round-trip needed.
   */
  async function openResetTabFromOtherPage() {
    let aliasOrEmail = null;
    try {
      const stored = await chrome.runtime.sendMessage({ type: 'getDetectedEmail' });
      if (stored && typeof stored.email === 'string') aliasOrEmail = stored.email;
    } catch { /* ignore */ }
    if (!aliasOrEmail) aliasOrEmail = findEmailInDom();
    if (!aliasOrEmail) {
      const manual = await askForEmail();
      if (!manual) return;
      aliasOrEmail = manual;
    }

    // Open the tab synchronously from the click context BEFORE we await
    // anything else — that keeps the user-gesture flag attached so popup
    // blockers (and Chrome's own gesture-required check) don't reject it.
    let opened = null;
    try {
      opened = window.open('https://starlink.com/auth/forgot-password', '_blank', 'noopener');
    } catch (e) {
      console.error('[smh] window.open failed', e);
    }

    // Now we can await — write the bridge value for the new tab's
    // content script to pick up at document_idle. Page load takes
    // ~500ms+ so this write always lands first.
    try {
      await chrome.storage.session.set({
        pendingResetEmail: aliasOrEmail,
        pendingResetEmailAt: Date.now(),
      });
    } catch (e) {
      console.warn('[smh] storage.session.set failed', e);
    }

    if (opened) {
      setResetButtonState('idle', RESET_IDLE_LABEL);
      showMessage(EXT_STRINGS.msg_reset_tab_opened, 'info');
    } else {
      // window.open returned null — almost always means a popup blocker
      // bit. Surface a clear message so the user can react instead of
      // staring at an unchanged page.
      setResetButtonState('error', EXT_STRINGS.reset_open_failed);
      showMessage(EXT_STRINGS.msg_reset_tab_blocked, 'error');
      scheduleResetBtnReset();
    }
  }

  /** Second click — runs ON /auth/forgot-password to fetch the link.
   *
   *  Email source priority (most authoritative first):
   *    1. The form input value (works before Submit, when the form is
   *       still mounted and reflects any manual edit the user made).
   *    2. Email mentioned in the page's visible text — the success
   *       state shows "You'll receive an email to <addr>", so this
   *       covers the post-Submit case where the input is unmounted.
   *    3. The session-storage bridge value set when the original tab
   *       opened this one (fallback for edge cases where the success
   *       text doesn't render or uses a non-standard format).
   *    4. Manual entry modal (last resort).
   */
  async function fetchLinkOnResetPage() {
    let aliasOrEmail = null;

    const input = findForgotPasswordEmailInput();
    if (input && typeof input.value === 'string') {
      const v = input.value.trim().toLowerCase();
      if (EMAIL_REGEX.test(v)) aliasOrEmail = v;
    }
    if (!aliasOrEmail) {
      const fromText = findEmailInPageText();
      if (fromText && EMAIL_REGEX.test(fromText)) aliasOrEmail = fromText;
    }
    if (!aliasOrEmail) {
      try {
        const data = await chrome.storage.session.get('pendingResetEmail');
        if (data && typeof data.pendingResetEmail === 'string' && EMAIL_REGEX.test(data.pendingResetEmail)) {
          aliasOrEmail = data.pendingResetEmail;
        }
      } catch { /* ignore */ }
    }
    if (!aliasOrEmail) {
      const manual = await askForEmail();
      if (!manual) return;
      aliasOrEmail = manual;
    }

    setResetButtonState('busy', EXT_STRINGS.reset_busy);
    showMessage(EXT_STRINGS.msg_reset_searching, 'info');

    let response;
    try {
      response = await chrome.runtime.sendMessage({ type: 'fetchResetLink', aliasOrEmail });
    } catch {
      setResetButtonState('error', EXT_STRINGS.btn_error);
      showMessage(EXT_STRINGS.msg_ext_error_retry, 'error');
      scheduleResetBtnReset();
      return;
    }

    if (response && response.success && typeof response.link === 'string') {
      const copied = await copyText(response.link);
      setResetButtonState('success', copied ? EXT_STRINGS.btn_success_copied : EXT_STRINGS.btn_success_manual);
      showResetLinkBox(response.link, copied);
      scheduleResetBtnReset();
      return;
    }

    const status = response && response.status ? response.status : 'error';
    const fallback = (response && typeof response.message === 'string') ? response.message : EXT_STRINGS.generic_unexpected;
    const safe = arabicMessageFor(status) || fallback;
    switch (status) {
      case 'not_found':
      case 'empty':
        setResetButtonState('warn', EXT_STRINGS.reset_link_not_arrived);
        showMessage(EXT_STRINGS.msg_reset_link_not_arrived, 'warn');
        break;
      case 'unauthorized':
      case 'forbidden':
      case 'not_configured':
      case 'permission_required':
        setResetButtonState('error', EXT_STRINGS.btn_permission_error);
        showMessage(safe, 'error');
        break;
      case 'token_expired':
      case 'reconnect_required':
        setResetButtonState('error', EXT_STRINGS.btn_reconnect_required);
        showMessage(safe, 'error');
        break;
      case 'rate_limited':
        setResetButtonState('warn', EXT_STRINGS.btn_too_many);
        showMessage(safe, 'warn');
        break;
      case 'timeout':
      case 'network_error':
        setResetButtonState('warn', EXT_STRINGS.btn_try_again);
        showMessage(safe, 'warn');
        break;
      default:
        setResetButtonState('error', EXT_STRINGS.btn_error);
        showMessage(safe, 'error');
    }
    scheduleResetBtnReset();
  }

  /** Generic text copier — used by both flows. */
  async function copyText(s) {
    try { await navigator.clipboard.writeText(s); return true; } catch { return false; }
  }

  /** Arabic friendly text for the well-known backend status codes. */
  function arabicMessageFor(status) {
    switch (status) {
      case 'not_found':       return EXT_STRINGS.status_not_found;
      case 'empty':           return EXT_STRINGS.status_empty;
      case 'rate_limited':    return EXT_STRINGS.status_rate_limited;
      case 'unauthorized':
      case 'forbidden':
      case 'not_configured':  return EXT_STRINGS.status_no_permission;
      case 'permission_required': return EXT_STRINGS.status_permission_required;
      case 'auth_error':      return EXT_STRINGS.status_auth_error;
      case 'token_expired':
      case 'reconnect_required':  return EXT_STRINGS.status_reconnect_required;
      case 'timeout':         return EXT_STRINGS.status_timeout;
      case 'network_error':   return EXT_STRINGS.status_network_error;
      default:                return null;
    }
  }

  // -- Clipboard helpers ----------------------------------------------------

  async function copyCode(code) {
    try {
      await navigator.clipboard.writeText(code);
      return true;
    } catch {
      return false;
    }
  }

  // -- Bootstrap -----------------------------------------------------------

  function tryInject() {
    // Mount on:
    //   - 2FA-shaped pages       (verify / OTP / one-time-code inputs)
    //   - login-shaped pages     (login, sign-in, forgot-password, set-password)
    //   - Starlink's Settings page, and no other page of the account
    // The reset-password button is hidden on /account/* — the user is
    // already logged in there, so the public forgot-password flow doesn't
    // belong on screen. Account settings cover password changes.
    //
    // Outside the account, once shown it stays: a sign-in form re-rendering
    // is not a reason to take it away (and nothing below has to be asked).
    if (!isAccountPage() && buttonHost && document.body.contains(buttonHost)) return;
    if (!helperBelongsHere()) {
      // Inside the account the route alone decides: leaving Settings — for
      // Home, a line, billing — takes the button with it.
      if (isAccountPage()) removeButton();
      return;
    }
    injectButton();
    if (isAccountPage()) {
      const rb = document.getElementById('smh-reset-button');
      if (rb) rb.style.display = 'none';
    }
  }

  /* -------------------------------------------------------------------------
   * Auto-fill the forgot-password form
   * -------------------------------------------------------------------------
   * The reset button in the original tab stashes the user's email in
   * chrome.storage.session under "pendingResetEmail" and opens
   * /auth/forgot-password. Here we pick up that email, find the page's
   * email field by its stable attributes (name="email" / type="email"),
   * and fill it. The page is React (MUI), so a plain `input.value = "..."`
   * doesn't reach React's state — we use the native value setter on the
   * prototype so React's onChange listener fires and the Submit button
   * un-disables. The user still has to click Submit themselves so the
   * captcha in the page can solve.
   *
   * One-shot: the storage key is cleared after a successful fill so an
   * unrelated re-visit to /auth/forgot-password doesn't get pre-filled
   * with a stale email.
   * ----------------------------------------------------------------------- */

  function isOnForgotPasswordPage() {
    return /\/auth\/forgot-password\b/i.test(location.pathname);
  }

  /**
   * React-friendly value setter. The native HTMLInputElement value
   * setter on the prototype writes through to the DOM AND triggers
   * React's input change tracking; just assigning input.value bypasses
   * React entirely and the form stays in its "empty/disabled" state.
   */
  function setReactInputValue(input, value) {
    const proto = window.HTMLInputElement.prototype;
    const desc  = Object.getOwnPropertyDescriptor(proto, 'value');
    if (desc && typeof desc.set === 'function') {
      desc.set.call(input, value);
    } else {
      input.value = value;
    }
    input.dispatchEvent(new Event('input',  { bubbles: true }));
    input.dispatchEvent(new Event('change', { bubbles: true }));
  }

  function findForgotPasswordEmailInput() {
    return (
      document.querySelector('input[name="email"][type="email"]') ||
      document.querySelector('input[type="email"]') ||
      document.querySelector('input[autocomplete="email"]')
    );
  }

  async function tryAutoFillForgotPassword() {
    if (!isOnForgotPasswordPage()) return;

    let email = null;
    try {
      const data = await chrome.storage.session.get(['pendingResetEmail', 'pendingResetEmailAt']);
      // 5-minute TTL on the bridge so a stale value doesn't ambush a
      // user who later opens /auth/forgot-password manually.
      const at = Number(data.pendingResetEmailAt ?? 0);
      if (typeof data.pendingResetEmail === 'string' && Date.now() - at < 5 * 60 * 1000) {
        email = data.pendingResetEmail;
      }
    } catch { /* storage may be unavailable in some contexts; ignore */ }

    if (!email) return;

    const input = findForgotPasswordEmailInput();
    if (!input || !isVisible(input)) return;

    setReactInputValue(input, email);
    input.focus();

    // Don't clear the bridge here. After Submit, the page swaps the
    // form for a "Password Reset Requested — you'll receive an email
    // to user@example.com" panel; the input is gone. The second click
    // (the one that actually fetches the link) needs to recover the
    // email from somewhere, and the bridge is one of the fallbacks.
    // The 5-min TTL set when this value was first written is enough
    // staleness protection inside a session, and chrome.storage.session
    // clears itself when the browser closes.
  }

  /**
   * Scrape any plausible email address out of the visible page text.
   * The reset success state shows "You'll receive an email to <addr>",
   * which gives us a clean source even after the input has unmounted.
   * Conservative: returns the FIRST match — that text panel mentions
   * exactly one email, the target of the reset.
   */
  function findEmailInPageText() {
    if (!document.body) return null;
    const text = document.body.innerText || '';
    const m = text.match(/[A-Za-z0-9._\-+]+@[A-Za-z0-9.\-]+\.[A-Za-z]{2,}/);
    return m ? m[0].toLowerCase() : null;
  }

  /*
   * The two buttons above are actions in the registry the operations menu and
   * the keyboard shortcuts share (ops/action-registry.js, one per page world).
   * A click invokes the id, exactly as a shortcut does, so both reach the
   * same handler through the same guard. Available only where the helper is
   * on screen — and the reset link never on /account/*, where it is hidden.
   */
  const actions = OPS_ACTION_REGISTRY.shared({
    catalog: OPS_ACTION_CATALOG,
    contextAlive: () => {
      try {
        return Boolean(chrome.runtime && chrome.runtime.id);
      } catch {
        return false;
      }
    },
    onError: (e) => console.error('[Levant OPS] action', e),
  });
  const helperShown = () => Boolean(buttonHost && document.body && document.body.contains(buttonHost));
  actions.register('auth.fetchCode', {
    available: () => helperShown(),
    execute: () => onGetCodeClicked(),
    // The button stays usable right after a result: fetching a fresh code is
    // the reason it exists.
    cooldownMs: 0,
  });
  actions.register('auth.resetPassword', {
    available: () => helperShown() && !isAccountPage(),
    execute: () => onResetPasswordClicked(),
    cooldownMs: 0,
  });

  watchEmailInputs();
  tryInject();
  void tryAutoFillForgotPassword();
  // Pre-warm the logged-in email on /account/* so the code button is
  // instant when clicked. Best-effort; failures are ignored.
  if (isAccountPage()) void detectAccountEmail();

  /*
   * Starlink is a single-page app: the address changes without a page load,
   * and this content script's world never sees the page's own pushState. A
   * changed path is noticed from the Navigation API when Chrome has it,
   * from back/forward, and — the fallback the other content scripts use —
   * a one-second comparison of one string.
   */
  let lastPath = location.pathname;
  const onRoute = () => {
    if (location.pathname === lastPath) return;
    lastPath = location.pathname;
    tryInject();
    watchDom();
  };
  window.addEventListener('popstate', onRoute);
  try {
    if (window.navigation && typeof window.navigation.addEventListener === 'function') {
      window.navigation.addEventListener('currententrychange', onRoute);
    }
  } catch { /* no Navigation API: the interval below still notices */ }
  setInterval(onRoute, 1000);

  /*
   * Outside the account the DOM decides — a sign-in or code form, or the
   * forgot-password form, renders after this script's document_idle entry —
   * so the DOM is watched there, coalesced to one check per 250 ms. Inside
   * the account the route alone decides, and Starlink's constant
   * re-rendering is not watched at all. This used to run every check on
   * every DOM change of every page, forever.
   */
  const DOM_CHECK_MS = 250;
  let domCheck = null;
  let watching = false;
  const obs = new MutationObserver(() => {
    if (domCheck !== null) return;
    domCheck = setTimeout(() => {
      domCheck = null;
      tryInject();
      void tryAutoFillForgotPassword();
    }, DOM_CHECK_MS);
  });
  function watchDom() {
    const wanted = !isAccountPage();
    if (wanted === watching) return;
    watching = wanted;
    if (wanted) {
      obs.observe(document.documentElement, { childList: true, subtree: true });
    } else {
      obs.disconnect();
      if (domCheck !== null) { clearTimeout(domCheck); domCheck = null; }
    }
  }
  watchDom();
})();
