/**
 * Popup. Lets the user fetch a code without going to a portal page —
 * useful when the 2FA tab is in another window or when testing.
 *
 * The popup never holds the API token itself; it sends `fetchCode` to
 * the background worker, which reads the token from chrome.storage.local.
 *
 * UX:
 *   - The fetch button stays clickable after a successful fetch so the
 *     user can grab a fresh code without closing/reopening the popup.
 *   - The result panel shows the code + "تم النسخ" indicator and a
 *     manual copy button as a fallback.
 */

const SIX_DIGIT_REGEX = /^\d{6}$/;

const el = (id) => document.getElementById(id);

/**
 * The build line — what is installed in THIS browser, right now.
 *
 * The version comes from the manifest rather than a literal, so it can never
 * drift from the package it is describing. The matcher generation comes from
 * the module that holds the matcher, for the same reason: both facts are read
 * from the thing they describe.
 *
 * Shown because a sideloaded extension updates only when somebody reloads it,
 * and an old build is indistinguishable from a broken fix when all you have is
 * the operator's screenshot.
 */
function showBuild() {
  const line = el('build');
  if (!line) return;

  let version = '?';
  try {
    version = chrome.runtime.getManifest().version || '?';
  } catch { /* not available in this context; the label still renders */ }

  const matcher = globalThis.OPS_DEVICE_IDENTITY?.MATCHER_GENERATION || '?';
  line.textContent = `v${version} · matcher: ${matcher}`;
}

async function init() {
  showBuild();

  const settings = await chrome.runtime.sendMessage({ type: 'getSettings' });
  if (!settings || !settings.apiBaseUrl || !settings.hasToken) {
    setStatus(EXT_STRINGS.popup_not_configured, 'warn');
    el('fetch').disabled = true;
  } else {
    setStatus(EXT_STRINGS.popup_ready);
  }

  const detected = await chrome.runtime.sendMessage({ type: 'getDetectedEmail' });
  if (detected && typeof detected.email === 'string') {
    el('alias').value = detected.email;
  }

  el('fetch').addEventListener('click', onFetch);
  el('alias').addEventListener('keydown', (e) => { if (e.key === 'Enter') onFetch(); });
  el('open-options').addEventListener('click', () => chrome.runtime.openOptionsPage());
}

function setStatus(text, kind) {
  const node = el('status');
  node.textContent = text;
  node.className = 'status' + (kind ? ' ' + kind : '');
}

function clearChildren(node) {
  while (node && node.firstChild) node.removeChild(node.firstChild);
}

function showResult(kind, body) {
  const node = el('result');
  node.className = 'result ' + kind;
  clearChildren(node);
  for (const child of body) node.appendChild(child);
}

async function onFetch() {
  const value = (el('alias').value || '').trim();
  if (!value) {
    setStatus(EXT_STRINGS.popup_enter_value, 'warn');
    return;
  }
  if (!/^[A-Za-z0-9._\-+@]+$/.test(value) || value.length > 120) {
    setStatus(EXT_STRINGS.popup_invalid_chars, 'warn');
    return;
  }

  el('fetch').disabled = true;
  setStatus(EXT_STRINGS.searching);

  let response;
  try {
    response = await chrome.runtime.sendMessage({ type: 'fetchCode', aliasOrEmail: value });
  } catch {
    setStatus(EXT_STRINGS.msg_ext_error_retry, 'error');
    el('fetch').disabled = false;
    return;
  }

  if (response && response.success && SIX_DIGIT_REGEX.test(response.code || '')) {
    let copied = false;
    try { await navigator.clipboard.writeText(response.code); copied = true; } catch { /* noop */ }

    const codeSpan = document.createElement('div');
    codeSpan.className = 'code';
    codeSpan.textContent = response.code;

    const note = document.createElement('div');
    note.style.fontSize = '12px';
    note.style.marginTop = '4px';
    note.style.color = '#1a7f37';
    note.textContent = copied
      ? EXT_STRINGS.popup_copied_hint
      : EXT_STRINGS.popup_copy_manual;

    const copyBtn = document.createElement('button');
    copyBtn.type = 'button';
    copyBtn.textContent = EXT_STRINGS.popup_copy_again;
    copyBtn.style.width = 'auto';
    copyBtn.style.padding = '4px 10px';
    copyBtn.style.fontSize = '12px';
    copyBtn.style.marginTop = '6px';
    copyBtn.addEventListener('click', async () => {
      try { await navigator.clipboard.writeText(response.code); copyBtn.textContent = EXT_STRINGS.copy_done; }
      catch { copyBtn.textContent = EXT_STRINGS.copy_failed; }
    });

    showResult('success', [codeSpan, note, copyBtn]);
    setStatus(EXT_STRINGS.done);
  } else {
    const status = response && response.status ? response.status : 'error';
    const fallback = (response && typeof response.message === 'string')
      ? response.message
      : EXT_STRINGS.generic_unexpected;
    const msg = arabicMessageFor(status) || fallback;
    const warnStatuses = new Set(['not_found', 'empty', 'rate_limited', 'permission_required', 'timeout', 'network_error', 'reconnect_required', 'token_expired']);
    const kind = warnStatuses.has(status) ? 'warn' : 'error';

    const p = document.createElement('div');
    p.textContent = msg;
    showResult(kind, [p]);
    setStatus(msg, kind);
  }

  // CRITICAL: re-enable the button so the user can fetch a fresh code
  // without refreshing the page or reopening the popup.
  el('fetch').disabled = false;
}

/** Local Arabic friendly text for the well-known backend status codes. */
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

init();
