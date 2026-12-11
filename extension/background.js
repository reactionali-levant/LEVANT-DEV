import './strings.js'; // sets globalThis.EXT_STRINGS before any handler runs
import './ops/sync-result.js'; // bounds server-authored manual review offers
import { createEventOutbox } from './event-outbox.js';
import { createAutoSyncQueue } from './auto-sync-queue.js';

/**
 * Starlink Mail Helper — background service worker (MV3).
 *
 * Responsibilities:
 *   - Owns all network I/O. Content scripts never touch fetch() so the API
 *     token never leaves the extension's privileged context.
 *   - Reads settings from chrome.storage.local on demand. Token lives only
 *     in storage; never in code, never logged.
 *   - Holds a lightweight in-memory cache of the most recent detected email
 *     (chrome.storage.session) so the popup and the 2FA page stay in sync
 *     across navigations within the same browser session.
 *
 * Message protocol (sendMessage / onMessage):
 *
 *   { type: 'getSettings' }
 *     → { apiBaseUrl, hasToken }
 *
 *   { type: 'setDetectedEmail', email }
 *     → { ok: true }
 *
 *   { type: 'getDetectedEmail' }
 *     → { email: string | null }
 *
 *   { type: 'fetchCode', aliasOrEmail, freshWithinSeconds? }
 *     → { success, status, code?, message, freshWithinSeconds }
 *       `freshWithinSeconds` (optional, 1..900) asks the backend for a code
 *       that ARRIVED within that many seconds — the sign-in assist measures it
 *       from the moment Sign In was pressed, so a code from an earlier attempt
 *       is never handed back as this attempt's. The response echoes the window
 *       the SERVER applied (null when none), so a caller can tell a filtered
 *       answer from one an older server returned unfiltered. The code button
 *       omits it and is unaffected.
 *       Errors are translated into safe public messages here; raw HTTP
 *       errors / stack traces never reach the page.
 */

const SESSION_KEY_EMAIL = 'detectedEmail';
const LOCAL_KEY_API_BASE = 'apiBaseUrl';
const LOCAL_KEY_TOKEN = 'apiToken';
// A random marker that changes whenever the token is set or removed — the
// identity of ONE pairing, without storing anything derived from the token.
// Only this worker writes it, or the token: pairToken() and endPairing()
// below, through one serialized chain (options.js asks by message).
const LOCAL_KEY_PAIRING = 'opsPairingEpoch';

// Per-attempt timeout. If the backend hangs, AbortController unblocks the
// fetch so the user is never stuck in "Searching…" forever.
const REQUEST_TIMEOUT_MS = 8000;

// Total wall-clock budget for one fetchCode message, including all retries.
// Caps worst-case latency seen by the user even if every attempt times out.
const OVERALL_TIMEOUT_MS = 12000;

// Retry policy mirrors the Telegram path on the backend: only transient
// "the email may not have arrived yet" outcomes are retried. Auth, validation,
// network, and timeout errors fail fast — retrying them just makes the user
// wait longer for the same outcome.
const RETRY_STATUSES = new Set(['not_found', 'empty']);
const MAX_RETRY_ATTEMPTS = 2;       // extra attempts after the first call
const RETRY_DELAY_MS = 1000;

// Per-alias click throttle. Prevents an accidental rapid double-click
// from spending two backend rate-limit slots. We deliberately do NOT
// cache successful results: the user clicks Get Code precisely BECAUSE
// the previous code expired, so handing them back the same value is
// exactly the wrong behavior. Backend rate-limit is still authoritative.
const THROTTLE_MS = 1000;
const lastCallAt = new Map(); // aliasOrEmail → timestamp ms

/** Allowed message types — anything else is rejected. */
const HANDLERS = {
  getSettings: handleGetSettings,
  setDetectedEmail: handleSetDetectedEmail,
  getDetectedEmail: handleGetDetectedEmail,
  fetchCode: handleFetchCode,

  // Sign-in accessibility assist: the pending sign-in attempt, kept in the
  // worker (chrome.storage.session) keyed by the asking tab so it survives the
  // full-page navigation to the OTP step and cannot leak to another tab. Never
  // holds a password or an OTP. Gated by isAllowedTabUrl like the code path —
  // /auth/* and /account/* on the Starlink host only.
  assistNoteEmail: handleAssistNoteEmail,
  assistMarkSubmission: handleAssistMarkSubmission,
  assistGetAttempt: handleAssistGetAttempt,
  assistClearAttempt: handleAssistClearAttempt,
  fetchResetLink: handleFetchResetLink,
  openForgotPasswordTab: handleOpenForgotPasswordTab,

  // Operations module. Same rule as everything above: the content script asks,
  // the worker calls, the token never leaves this file.
  opsCapabilities: handleOpsCapabilities,
  opsReserveBilling: handleOpsReserveBilling,
  opsVerifyBillingAllocation: handleOpsVerifyBillingAllocation,
  opsCommitBilling: handleOpsCommitBilling,
  opsReleaseBilling: handleOpsReleaseBilling,
  opsSendReport: handleOpsSendReport,
  opsProviderSync: handleOpsProviderSync,
  opsReportEvent: handleOpsReportEvent,
  opsAutoSync: handleOpsAutoSync,
  opsAccountContext: handleOpsAccountContext,
  opsPlanChangeClaim: handleOpsPlanChangeClaim,
  opsPlanChangeResult: handleOpsPlanChangeResult,
  opsProviderProductsCapture: handleOpsProviderProductsCapture,
};

/**
 * Pairing writes: a new token (a pairing code exchanged, or a legacy key) and
 * Unpair. Answered for the extension's own OPTIONS PAGE only — never a
 * content script, on Starlink or anywhere else, which could otherwise swap
 * the bearer token every request is sent with. Kept out of HANDLERS so the
 * per-page allow-lists below can never reach them.
 */
const PAIRING_HANDLERS = {
  pairingSetToken: handlePairingSetToken,
  pairingClear: handlePairingClear,
};

// One billing operation across ALL Starlink origins/tabs. Port lifetime owns
// the lock; the content script refuses further effects after disconnect, and
// an already-sent provider request is protected by its durable pending record.
chrome.runtime.onConnect.addListener((port) => {
  if (port.name !== 'levant-billing-operation') return;
  if (port.sender?.id !== chrome.runtime.id || !port.sender?.tab || !isStarlinkHost(port.sender.tab.url)) {
    port.disconnect(); return;
  }
  let disconnected = false;
  let release;
  const closed = new Promise(resolve => { release = resolve; });
  port.onDisconnect.addListener(() => { disconnected = true; release(); });
  // Heartbeats keep the MV3 worker alive while a decision dialog is open.
  port.onMessage.addListener(() => {});
  if (!navigator.locks?.request) { port.disconnect(); return; }
  navigator.locks.request('levant-billing-contact-operation', { mode: 'exclusive', ifAvailable: true }, async lock => {
    if (disconnected) return;
    port.postMessage({ granted: Boolean(lock) });
    if (lock) await closed;
  }).catch(() => { try { port.disconnect(); } catch {} });
});

chrome.runtime.onMessage.addListener((message, sender, sendResponse) => {
  const pairingHandler = message && typeof message.type === 'string'
    && Object.prototype.hasOwnProperty.call(PAIRING_HANDLERS, message.type) ? PAIRING_HANDLERS[message.type] : null;
  if (pairingHandler) {
    if (!isOptionsPage(sender)) {
      sendResponse({ ok: false, error: 'forbidden' });
      return false;
    }
    Promise.resolve()
      .then(() => pairingHandler(message))
      .then((result) => sendResponse(result))
      .catch(() => sendResponse({ ok: false, error: 'error' }));
    return true;
  }

  const handler = message && typeof message.type === 'string' ? HANDLERS[message.type] : null;
  if (!handler) {
    sendResponse({ success: false, status: 'bad_request', message: EXT_STRINGS.bg_unknown_message });
    return false;
  }
  /*
   * Reject messages from unexpected origins. Content-script messages have
   * sender.tab; extension-page messages (popup, options) do not.
   *
   * The policy is PER HANDLER, which is stricter than the single allow-list it
   * replaced rather than looser. The operations menu runs across the Starlink
   * app, so its handlers accept any path on the host; the code and reset
   * handlers keep exactly the two paths they have always had. Widening
   * `isAllowedTabUrl()` for everybody would have been the easy change and the
   * wrong one — it would have handed the code endpoints a broader origin they
   * never needed.
   */
  if (sender.tab) {
    const allowed = OPS_HANDLER_TYPES.has(message.type)
      ? isStarlinkHost(sender.tab.url)
      : isAllowedTabUrl(sender.tab.url);
    if (!allowed) {
      sendResponse({ success: false, status: 'forbidden', message: EXT_STRINGS.bg_origin_not_allowed });
      return false;
    }
  }
  // Run async handler and reply when done.
  Promise.resolve()
    .then(() => handler(message, sender))
    .then((result) => sendResponse(result))
    .catch(() => sendResponse({ success: false, status: 'error', message: EXT_STRINGS.bg_unexpected_error }));
  return true; // keep the channel open for async sendResponse
});

/**
 * This extension's options page, and nothing else. A content script's sender
 * carries the WEB page's URL (and this extension's id), so the URL decides;
 * compared as a string because a chrome-extension: URL has no origin a URL
 * parser everywhere agrees on. The options page opens in a tab, so a
 * `sender.tab` says nothing either way.
 */
function isOptionsPage(sender) {
  if (!sender || sender.id !== chrome.runtime.id || typeof sender.url !== 'string') return false;
  return sender.url.split(/[?#]/)[0] === chrome.runtime.getURL('options.html');
}

// Printable ASCII, no spaces: a bearer token is a header value, so nothing
// that could end the header line is ever stored as one.
const PAIRING_TOKEN = /^[\x21-\x7E]{20,200}$/;

/** A token the options page obtained: paired, as a new pairing. The token is never echoed back. */
async function handlePairingSetToken({ token }) {
  if (typeof token !== 'string' || !PAIRING_TOKEN.test(token)) return { ok: false, error: 'invalid_token' };
  await pairToken(token);
  return { ok: true };
}

/** Unpair, from the options page: the same end an expired token gets. */
async function handlePairingClear() {
  await endPairing();
  return { ok: true };
}

function isAllowedTabUrl(url) {
  if (typeof url !== 'string') return false;
  try {
    const u = new URL(url);
    if (u.hostname !== 'starlink.com' && u.hostname !== 'www.starlink.com') return false;
    return u.pathname.startsWith('/auth/') || u.pathname.startsWith('/account/');
  } catch {
    return false;
  }
}

async function handleGetSettings() {
  const local = await chrome.storage.local.get([LOCAL_KEY_API_BASE, LOCAL_KEY_TOKEN]);
  return {
    apiBaseUrl: local[LOCAL_KEY_API_BASE] || '',
    hasToken: typeof local[LOCAL_KEY_TOKEN] === 'string' && local[LOCAL_KEY_TOKEN].length > 0,
  };
}

async function handleSetDetectedEmail({ email }) {
  if (typeof email !== 'string') return { ok: false };
  const trimmed = email.trim().toLowerCase();
  if (!isLikelyEmail(trimmed)) return { ok: false };
  await chrome.storage.session.set({ [SESSION_KEY_EMAIL]: trimmed });
  return { ok: true };
}

async function handleGetDetectedEmail() {
  const data = await chrome.storage.session.get(SESSION_KEY_EMAIL);
  const value = data[SESSION_KEY_EMAIL];
  return { email: typeof value === 'string' ? value : null };
}

// -- Sign-in accessibility assist: the pending attempt, per tab --------------
//
// The content script can't know its own tab id or be trusted to key its own
// state; the worker does both from `sender`. One record per tab lives in
// chrome.storage.session (survives the OTP navigation and the worker being
// recycled, dies with the browser session). It holds only the attempt's
// timestamp and the account's email — NEVER the password or the OTP.
const ASSIST_ATTEMPT_PREFIX = 'assistAttempt:';
// A sign-in plus its code arriving and being typed is a short affair. An
// incomplete attempt older than this is abandoned, so a code can never be
// typed for a sign-in the person walked away from.
const ASSIST_ATTEMPT_TTL_MS = 180000; // 3 minutes

function assistKey(tabId) {
  return ASSIST_ATTEMPT_PREFIX + tabId;
}

/** The Starlink origin of the asking tab, or null when it is not one. */
function starlinkOrigin(url) {
  if (typeof url !== 'string') return null;
  try {
    const u = new URL(url);
    return (u.hostname === 'starlink.com' || u.hostname === 'www.starlink.com') ? u.origin : null;
  } catch {
    return null;
  }
}

async function assistRead(tabId, origin) {
  const key = assistKey(tabId);
  const rec = (await chrome.storage.session.get(key))[key] || null;
  // Expired, or belonging to a different origin than the tab now shows: drop it
  // rather than hand it back. Same-origin binding keeps one tab's attempt off
  // another site loaded into the same tab.
  if (!rec || rec.origin !== origin || !Number.isFinite(rec.expiresAt) || rec.expiresAt < Date.now()) {
    if (rec) await chrome.storage.session.remove(key);
    return null;
  }
  return rec;
}

/**
 * Stage 1 noted the account's email. Kept per tab so the password stage — where
 * Starlink no longer shows the email field — still knows the account. A
 * DIFFERENT email is an account switch: it abandons any pending submission so a
 * code is never fetched for the wrong account.
 */
async function handleAssistNoteEmail({ email }, sender) {
  const tabId = sender && sender.tab ? sender.tab.id : null;
  const origin = starlinkOrigin(sender && sender.tab ? sender.tab.url : null);
  if (tabId == null || !origin || typeof email !== 'string') return { ok: false };
  const mail = email.trim().toLowerCase();
  if (!isLikelyEmail(mail)) return { ok: false };

  const cur = await assistRead(tabId, origin);
  const record = (cur && cur.email === mail)
    ? { ...cur }
    : { origin, email: mail, submittedAt: null };
  record.expiresAt = Date.now() + ASSIST_ATTEMPT_TTL_MS;
  await chrome.storage.session.set({ [assistKey(tabId)]: record });
  return { ok: true };
}

/**
 * The person pressed Sign In (a trusted gesture the content script observed).
 * `submittedAt` is when the content script saw it — the 3-second wait and the
 * freshness window are both anchored here, not at the OTP page. The email is
 * the one just captured, or the stage-1 email already on record.
 */
async function handleAssistMarkSubmission({ submittedAt, email }, sender) {
  const tabId = sender && sender.tab ? sender.tab.id : null;
  const origin = starlinkOrigin(sender && sender.tab ? sender.tab.url : null);
  if (tabId == null || !origin) return { ok: false };

  const cur = await assistRead(tabId, origin);
  const at = Number.isFinite(submittedAt) ? submittedAt : Date.now();
  const mail = (typeof email === 'string' && isLikelyEmail(email.trim().toLowerCase()))
    ? email.trim().toLowerCase()
    : (cur ? cur.email : null);
  const record = { origin, email: mail, submittedAt: at, expiresAt: at + ASSIST_ATTEMPT_TTL_MS };
  await chrome.storage.session.set({ [assistKey(tabId)]: record });
  return { ok: true };
}

async function handleAssistGetAttempt(_message, sender) {
  const tabId = sender && sender.tab ? sender.tab.id : null;
  const origin = starlinkOrigin(sender && sender.tab ? sender.tab.url : null);
  if (tabId == null || !origin) return { attempt: null };
  const rec = await assistRead(tabId, origin);
  if (!rec) return { attempt: null };
  return {
    attempt: {
      submittedAt: rec.submittedAt,
      email: rec.email,
      hasSubmission: rec.submittedAt !== null,
    },
  };
}

async function handleAssistClearAttempt(_message, sender) {
  const tabId = sender && sender.tab ? sender.tab.id : null;
  if (tabId == null) return { ok: true };
  await chrome.storage.session.remove(assistKey(tabId));
  return { ok: true };
}

// A closed tab's attempt is dropped at once rather than waiting out its TTL.
// onRemoved carries no sensitive data, so it needs no extra permission; guarded
// in case chrome.tabs is absent (e.g. under test).
try {
  chrome.tabs.onRemoved.addListener((tabId) => {
    chrome.storage.session.remove(assistKey(tabId)).catch(() => { /* best effort */ });
  });
} catch { /* chrome.tabs unavailable: the TTL still reclaims the record */ }

// Mirror of LatestCodeRequest::MAX_FRESH_WITHIN_SECONDS — the server is still
// authoritative (it refuses a malformed window); this only stops the worker
// sending a value the server would reject.
const MAX_FRESH_WITHIN_SECONDS = 900;

/**
 * A freshness window the caller asked for, or null when it sent none. A value
 * that is present but not a whole 1..900 is rejected here rather than dropped:
 * silently sending the request without the window would hand back the stale
 * code the window exists to exclude.
 */
function normalizeFreshWithin(value) {
  if (value === null || value === undefined) return { ok: true, value: null };
  if (typeof value !== 'number' || !Number.isInteger(value) || value < 1 || value > MAX_FRESH_WITHIN_SECONDS) {
    return { ok: false, value: null };
  }
  return { ok: true, value };
}

async function handleFetchCode({ aliasOrEmail, freshWithinSeconds }) {
  if (!isAcceptableInput(aliasOrEmail)) {
    return { success: false, status: 'invalid_input', message: EXT_STRINGS.err_invalid_input };
  }

  const fresh = normalizeFreshWithin(freshWithinSeconds);
  if (!fresh.ok) {
    return { success: false, status: 'invalid_input', message: EXT_STRINGS.err_invalid_input };
  }

  const local = await chrome.storage.local.get([LOCAL_KEY_API_BASE, LOCAL_KEY_TOKEN]);
  const apiBaseUrl = local[LOCAL_KEY_API_BASE];
  const token = local[LOCAL_KEY_TOKEN];

  if (!apiBaseUrl || !token) {
    return {
      success: false,
      status: 'not_configured',
      message: EXT_STRINGS.err_not_configured,
    };
  }

  // The backend origin is registered as optional_host_permissions in the
  // manifest so users grant it per-install rather than at install-time.
  // Refuse rather than trigger a silent CORS failure if it hasn't been granted.
  const granted = await hasHostPermission(apiBaseUrl);
  if (!granted) {
    return {
      success: false,
      status: 'permission_required',
      message: EXT_STRINGS.err_permission_required,
    };
  }

  // Click-throttle: silently coalesce repeats inside the throttle window.
  // Note: this is per-alias, so the user can still query a different account.
  const last = lastCallAt.get(aliasOrEmail) || 0;
  const sinceLast = Date.now() - last;
  if (sinceLast < THROTTLE_MS) {
    return {
      success: false,
      status: 'rate_limited',
      message: EXT_STRINGS.err_rate_limited,
    };
  }
  lastCallAt.set(aliasOrEmail, Date.now());

  const url = joinUrl(apiBaseUrl, '/api/latest-code');
  const deadline = Date.now() + OVERALL_TIMEOUT_MS;

  // Retry only transient outcomes. Anything else (auth, validation, network,
  // timeout) returns immediately so the user is not kept waiting.
  let result = await callBackend(url, token, aliasOrEmail, remaining(deadline), fresh.value);
  for (let attempt = 1; attempt <= MAX_RETRY_ATTEMPTS; attempt++) {
    if (!RETRY_STATUSES.has(result.status)) break;
    if (remaining(deadline) <= RETRY_DELAY_MS + 250) break; // not enough budget for another attempt
    await sleep(RETRY_DELAY_MS);
    result = await callBackend(url, token, aliasOrEmail, remaining(deadline), fresh.value);
  }

  return result;
}

function remaining(deadline) {
  return Math.max(0, deadline - Date.now());
}

async function callBackend(url, token, aliasOrEmail, remainingMs, freshWithinSeconds = null) {
  // Use the smaller of (per-request timeout, remaining overall budget) so
  // the AbortController fires whichever bound trips first.
  const budget = Math.min(REQUEST_TIMEOUT_MS, Math.max(0, remainingMs ?? REQUEST_TIMEOUT_MS));
  if (budget === 0) {
    return { success: false, status: 'timeout', message: EXT_STRINGS.err_timeout };
  }
  const ctrl = new AbortController();
  const timer = setTimeout(() => ctrl.abort(), budget);

  try {
    const response = await fetch(url, {
      method: 'POST',
      mode: 'cors',
      cache: 'no-store',
      credentials: 'omit',
      headers: {
        'Content-Type': 'application/json',
        'Accept': 'application/json',
        'Authorization': `Bearer ${token}`,
        'X-Client-Source': 'extension',
      },
      body: JSON.stringify({
        alias_or_email: aliasOrEmail,
        source: 'extension',
        // Omitted entirely when null so the request is byte-for-byte what it
        // has always been for the code button. Only the sign-in assist sends it.
        ...(freshWithinSeconds !== null ? { fresh_within_seconds: freshWithinSeconds } : {}),
      }),
      signal: ctrl.signal,
    });

    if (response.status === 401 || response.status === 403) {
      // Drop into the JSON body to distinguish the new server codes:
      //   token_missing  → re-pair (very rarely seen — usually means the
      //                    Authorization header was dropped)
      //   token_expired  → token TTL passed; clear it locally + ask for re-pair
      //   token_legacy   → token doesn't carry the new ability; ask for re-pair
      //
      // For any of these we discard the local token so the user is forced
      // through the pairing flow instead of seeing repeated 401/403s.
      const body = await response.json().catch(() => null);
      const code = body && typeof body.code === 'string' ? body.code : null;

      if (code === 'token_expired' || code === 'token_legacy' || code === 'token_missing') {
        await endPairing();
        return {
          success: false,
          status: code === 'token_expired' ? 'token_expired' : 'reconnect_required',
          message: code === 'token_expired'
            ? EXT_STRINGS.err_token_expired
            : EXT_STRINGS.err_reconnect_required,
        };
      }

      if (response.status === 401) {
        return { success: false, status: 'unauthorized', message: EXT_STRINGS.err_unauthorized };
      }
      return { success: false, status: 'forbidden', message: EXT_STRINGS.err_forbidden_account };
    }
    if (response.status === 422) {
      return { success: false, status: 'invalid_input', message: EXT_STRINGS.err_invalid_input };
    }
    if (response.status === 429) {
      return { success: false, status: 'rate_limited', message: EXT_STRINGS.err_rate_limited };
    }
    if (!response.ok) {
      return { success: false, status: 'service_error', message: EXT_STRINGS.err_service_unavailable };
    }

    const json = await response.json().catch(() => null);
    if (!json || typeof json !== 'object') {
      return { success: false, status: 'service_error', message: EXT_STRINGS.err_unexpected_response };
    }

    return {
      success: Boolean(json.success) && typeof json.code === 'string',
      status: typeof json.status === 'string' ? json.status : 'unknown',
      code: typeof json.code === 'string' ? json.code : undefined,
      message: typeof json.message === 'string' ? json.message : EXT_STRINGS.done,
      // The window the SERVER reported applying. A number only when the server
      // read and honoured it; null (or a server that never echoed the key)
      // tells the assist the answer was NOT freshness-filtered, so it refuses
      // to type it. Integer-only: anything else collapses to null.
      freshWithinSeconds: Number.isInteger(json.fresh_within_seconds) ? json.fresh_within_seconds : null,
    };
  } catch (err) {
    // Never surface raw error text — it can leak the URL or token in some
    // browsers' wrapped errors. The two terminal cases are distinguished
    // for UX only:
    //   - AbortError → request budget elapsed → 'timeout'
    //   - everything else (TypeError, DNS, TLS, …) → 'network_error'
    if (err && err.name === 'AbortError') {
      return {
        success: false,
        status: 'timeout',
        message: EXT_STRINGS.err_backend_no_response,
      };
    }
    return {
      success: false,
      status: 'network_error',
      message: EXT_STRINGS.err_network,
    };
  } finally {
    clearTimeout(timer);
  }
}

function sleep(ms) {
  return new Promise((resolve) => setTimeout(resolve, ms));
}

/**
 * Returns true when the user has granted the extension permission to make
 * cross-origin requests to the backend host. This is required for our
 * fetch() to succeed under MV3 CORS rules.
 */
async function hasHostPermission(apiBaseUrl) {
  try {
    const u = new URL(apiBaseUrl);
    const origin = `${u.protocol}//${u.host}/*`;
    return await chrome.permissions.contains({ origins: [origin] });
  } catch {
    return false;
  }
}

function isLikelyEmail(value) {
  return /^[a-z0-9._\-+]+@[a-z0-9.\-]+\.[a-z]{2,}$/i.test(value);
}

/**
 * Mirror of the server-side LatestCodeRequest regex. Accepts either a short
 * alias (m600, bg-25) or a full email. Anything else is rejected before we
 * even hit the network.
 */
function isAcceptableInput(value) {
  return typeof value === 'string'
    && value.length > 0
    && value.length <= 120
    && /^[A-Za-z0-9._\-+@]+$/.test(value);
}

function joinUrl(base, path) {
  return base.replace(/\/+$/, '') + (path.startsWith('/') ? path : '/' + path);
}

/* -------------------------------------------------------------------------
 *  Password-reset flow
 * -------------------------------------------------------------------------
 *  The platform never POSTs Starlink's forgot-password form server-side
 *  because the captcha token is bound to the browser session that solved
 *  it. The user submits the form themselves on starlink.com, and our
 *  backend just polls the company mailbox for the resulting reset email
 *  and pulls the set-password URL out of it.
 *
 *  openForgotPasswordTab opens https://starlink.com/auth/forgot-password
 *  in a new tab so the user can submit. Email is passed as a query param;
 *  Starlink's form may auto-fill from it.
 *
 *  fetchResetLink calls /api/starlink/fetch-reset-link with a longer
 *  client-side budget than fetchCode (reset emails take 10–30s vs.
 *  code emails which are typically immediate). The backend itself also
 *  retries internally, so this is belt and braces.
 * ----------------------------------------------------------------------- */

const RESET_REQUEST_TIMEOUT_MS = 25000;
const RESET_OVERALL_TIMEOUT_MS = 30000;
const RESET_RETRY_STATUSES = new Set(['not_found', 'empty']);
const RESET_MAX_RETRY_ATTEMPTS = 3;
const RESET_RETRY_DELAY_MS = 3000;

async function handleOpenForgotPasswordTab({ email }) {
  const safeEmail = typeof email === 'string' && isLikelyEmail(email.trim().toLowerCase())
    ? email.trim().toLowerCase()
    : null;

  // Stash the email in session storage so the content script on the new
  // tab can pick it up and auto-fill the form. Starlink ignores ?email=
  // in the URL, so we don't bother with a query param. Storage is
  // session-scoped (cleared when the browser closes) and never written
  // to disk.
  if (safeEmail) {
    try { await chrome.storage.session.set({ pendingResetEmail: safeEmail, pendingResetEmailAt: Date.now() }); }
    catch { /* best-effort */ }
  }

  try {
    await chrome.tabs.create({ url: 'https://starlink.com/auth/forgot-password', active: true });
    return { ok: true };
  } catch {
    return { ok: false };
  }
}

async function handleFetchResetLink({ aliasOrEmail }) {
  if (!isAcceptableInput(aliasOrEmail)) {
    return { success: false, status: 'invalid_input', message: EXT_STRINGS.err_invalid_input };
  }

  const local = await chrome.storage.local.get([LOCAL_KEY_API_BASE, LOCAL_KEY_TOKEN]);
  const apiBaseUrl = local[LOCAL_KEY_API_BASE];
  const token = local[LOCAL_KEY_TOKEN];

  if (!apiBaseUrl || !token) {
    return {
      success: false,
      status: 'not_configured',
      message: EXT_STRINGS.err_not_configured,
    };
  }
  const granted = await hasHostPermission(apiBaseUrl);
  if (!granted) {
    return {
      success: false,
      status: 'permission_required',
      message: EXT_STRINGS.err_permission_required,
    };
  }

  const url = joinUrl(apiBaseUrl, '/api/starlink/fetch-reset-link');
  const deadline = Date.now() + RESET_OVERALL_TIMEOUT_MS;

  let result = await callResetBackend(url, token, aliasOrEmail, remaining(deadline));
  for (let attempt = 1; attempt <= RESET_MAX_RETRY_ATTEMPTS; attempt++) {
    if (!RESET_RETRY_STATUSES.has(result.status)) break;
    if (remaining(deadline) <= RESET_RETRY_DELAY_MS + 500) break;
    await sleep(RESET_RETRY_DELAY_MS);
    result = await callResetBackend(url, token, aliasOrEmail, remaining(deadline));
  }

  return result;
}

async function callResetBackend(url, token, aliasOrEmail, remainingMs) {
  const budget = Math.min(RESET_REQUEST_TIMEOUT_MS, Math.max(0, remainingMs ?? RESET_REQUEST_TIMEOUT_MS));
  if (budget === 0) {
    return { success: false, status: 'timeout', message: EXT_STRINGS.err_timeout };
  }
  const ctrl = new AbortController();
  const timer = setTimeout(() => ctrl.abort(), budget);
  try {
    const response = await fetch(url, {
      method: 'POST',
      mode: 'cors',
      cache: 'no-store',
      credentials: 'omit',
      headers: {
        'Content-Type': 'application/json',
        'Accept': 'application/json',
        'Authorization': `Bearer ${token}`,
        'X-Client-Source': 'extension',
      },
      body: JSON.stringify({
        alias_or_email: aliasOrEmail,
        source: 'extension',
      }),
      signal: ctrl.signal,
    });

    if (response.status === 401 || response.status === 403) {
      const body = await response.json().catch(() => null);
      const code = body && typeof body.code === 'string' ? body.code : null;
      const status = body && typeof body.status === 'string' ? body.status : null;
      if (status === 'forbidden_account') {
        return {
          success: false,
          status: 'forbidden',
          message: (body && typeof body.message === 'string') ? body.message : EXT_STRINGS.err_forbidden_account,
        };
      }
      if (code === 'token_expired' || code === 'token_legacy' || code === 'token_missing') {
        await endPairing();
        return {
          success: false,
          status: code === 'token_expired' ? 'token_expired' : 'reconnect_required',
          message: EXT_STRINGS.err_reconnect_required,
        };
      }
      return { success: false, status: 'unauthorized', message: EXT_STRINGS.err_unauthorized };
    }
    if (response.status === 422) {
      return { success: false, status: 'invalid_input', message: EXT_STRINGS.err_invalid_input };
    }
    if (response.status === 429) {
      return { success: false, status: 'rate_limited', message: EXT_STRINGS.err_rate_limited };
    }
    if (!response.ok) {
      return { success: false, status: 'service_error', message: EXT_STRINGS.err_service_unavailable };
    }

    const json = await response.json().catch(() => null);
    if (!json || typeof json !== 'object') {
      return { success: false, status: 'service_error', message: EXT_STRINGS.err_unexpected_response };
    }
    return {
      success: Boolean(json.success) && typeof json.link === 'string',
      status: typeof json.status === 'string' ? json.status : 'unknown',
      link: typeof json.link === 'string' ? json.link : undefined,
      message: typeof json.message === 'string' ? json.message : '',
    };
  } catch (err) {
    if (err && err.name === 'AbortError') {
      return { success: false, status: 'timeout', message: EXT_STRINGS.err_backend_no_response };
    }
    return { success: false, status: 'network_error', message: EXT_STRINGS.err_network };
  } finally {
    clearTimeout(timer);
  }
}

/* ==========================================================================
 * Operations bridge — the unified extension's second module
 * ==========================================================================
 *
 * Everything the operations content script needs from LEVANT arrives here,
 * for the reason the code module already exists: this is the only context that
 * holds the bearer token. `ops/ops.js` cannot read it and does not ask —
 * `getSettings` returns `hasToken`, a boolean, and always has.
 *
 * Starlink calls deliberately do NOT come through here. Those are same-origin
 * requests carrying the page's own session; issued from a worker they become
 * cross-origin requests from an extension origin, which changes cookie
 * attachment and would turn proven calls into a new failure mode for the sake
 * of symmetry.
 */

/** Operations calls are short and user-initiated; a long hang helps nobody. */
const OPS_TIMEOUT_MS = 12000;

/**
 * Which paths each handler will accept a message from.
 *
 * Per-handler rather than one widened global allow-list, which is stricter than
 * what came before rather than looser. The operations menu runs across the
 * Starlink app, so its handlers accept any path on the host; the code and reset
 * handlers keep the two paths they have always had. Widening
 * `isAllowedTabUrl()` for everybody would have been the easy change and the
 * wrong one.
 */
const OPS_HANDLER_TYPES = new Set([
  'opsCapabilities',
  'opsReserveBilling',
  'opsVerifyBillingAllocation',
  'opsCommitBilling',
  'opsReleaseBilling',
  'opsSendReport',
  'opsProviderSync',
  'opsReportEvent',
  'opsAutoSync',
  'opsAccountContext',
  'opsPlanChangeClaim',
  'opsPlanChangeResult',
  'opsProviderProductsCapture',
]);

function isStarlinkHost(url) {
  if (typeof url !== 'string') return false;
  try {
    const u = new URL(url);
    return u.hostname === 'starlink.com' || u.hostname === 'www.starlink.com';
  } catch {
    return false;
  }
}

async function opsSettings() {
  const bag = await chrome.storage.local.get([LOCAL_KEY_API_BASE, LOCAL_KEY_TOKEN]);
  return {
    apiBaseUrl: (bag[LOCAL_KEY_API_BASE] || '').replace(/\/+$/, ''),
    apiToken: bag[LOCAL_KEY_TOKEN] || '',
  };
}

/**
 * One authenticated call to LEVANT.
 *
 * Never surfaces a raw error or a raw response body: a wrapped fetch error can
 * contain the request URL, and the Authorization header travels with it.
 * `retryable` is the client's cue that a retry could help — a transport failure
 * or a 5xx — and is false for every refusal, because retrying a deterministic
 * "no" only makes the operator wait for it twice.
 */
async function opsRequest(method, path, body, settings = null) {
  // `settings`: a caller that has already read the token WITH the pairing it
  // belongs to (settingsForPairing) sends with exactly that one — an event
  // delivery, an automatic sync; everybody else reads the current one here.
  const { apiBaseUrl, apiToken } = settings || (await opsSettings());
  if (!apiBaseUrl || !apiToken) {
    return { ok: false, error: 'not_paired', retryable: false, message: EXT_STRINGS.ops_not_paired };
  }

  const controller = new AbortController();
  const timer = setTimeout(() => controller.abort(), OPS_TIMEOUT_MS);

  let response;
  try {
    response = await fetch(`${apiBaseUrl}${path}`, {
      method,
      credentials: 'omit',
      signal: controller.signal,
      headers: {
        'Content-Type': 'application/json',
        Accept: 'application/json',
        Authorization: `Bearer ${apiToken}`,
      },
      body: body === undefined ? undefined : JSON.stringify(body),
    });
  } catch {
    return { ok: false, error: 'network', status: null, retryable: true, message: EXT_STRINGS.ops_network };
  } finally {
    clearTimeout(timer);
  }

  let payload = null;
  try {
    payload = await response.json();
  } catch {
    payload = null;
  }

  if (response.ok) {
    return { ok: true, status: response.status, data: payload || {} };
  }

  const code = (payload && payload.code) || 'error';

  // The self-healing path the code module already has: a token the server no
  // longer accepts is discarded locally so the user is pushed to re-pair
  // instead of failing the same way forever.
  if ((response.status === 401 || response.status === 403)
      && (code === 'token_expired' || code === 'token_missing')) {
    // A token read with its pairing ends THAT pairing only: the browser may
    // have been paired again while this request was out.
    try { await endPairing(settings ? settings.pairing : null); } catch {}
    return { ok: false, error: 'reconnect_required', status: response.status, retryable: false, message: EXT_STRINGS.ops_reconnect };
  }

  // A code-only token from before the unified update. NOT a failure to retry
  // and NOT a reason to discard the token — it still fetches codes perfectly.
  if (response.status === 403 && code === 'token_legacy') {
    return { ok: false, error: 'reconnect_required', status: response.status, retryable: false, message: EXT_STRINGS.ops_reconnect };
  }

  return {
    ok: false,
    error: code,
    status: response.status,
    retryable: response.status >= 500,
    message: opsMessageFor(code),
    // How a «تغيير الباقة» request is already held — one word from a closed
    // list, the only part of a refusal body ever passed on.
    ...(payload && OPS_PLAN_HOLDS.has(payload.hold) ? { hold: payload.hold } : {}),
  };
}

function opsMessageFor(code) {
  const table = {
    forbidden: EXT_STRINGS.ops_forbidden,
    account_not_matched: EXT_STRINGS.ops_account_not_matched,
    // Distinct from the one above on purpose: "we could not find the device"
    // and "your own records disagree about it" need different actions.
    identity_conflict: EXT_STRINGS.ops_identity_conflict,
    billing_family_exhausted: EXT_STRINGS.ops_family_exhausted,
    reservation_expired: EXT_STRINGS.ops_reservation_expired,
    reservation_not_found: EXT_STRINGS.ops_reservation_expired,
    reservation_not_active: EXT_STRINGS.ops_reservation_expired,
    billing_account_conflict: EXT_STRINGS.ops_billing_conflict,
    ops_report_too_long: EXT_STRINGS.ops_report_too_long,
    ops_report_not_configured: EXT_STRINGS.ops_report_not_configured,
    ops_report_delivery_failed: EXT_STRINGS.ops_report_failed,
    alias_missing: EXT_STRINGS.ops_alias_missing,
    alias_ambiguous: EXT_STRINGS.ops_alias_ambiguous,
    device_registered_elsewhere: EXT_STRINGS.ops_device_registered_elsewhere,
    provider_sync_disabled: EXT_STRINGS.ops_sync_disabled,
    provider_sync_in_progress: EXT_STRINGS.ops_sync_in_progress,
    provider_sync_operation_reused: EXT_STRINGS.ops_sync_operation_reused,
    provider_sync_snapshot_unsupported: EXT_STRINGS.ops_sync_unsupported,
    operation_event_reused: EXT_STRINGS.ops_generic_failure,
  };
  return table[code] || EXT_STRINGS.ops_generic_failure;
}

async function handleOpsCapabilities() {
  const res = await opsRequest('GET', '/api/starlink/operations/capabilities');
  if (!res.ok) return res;
  // The menu asks this on every Starlink page: an idle moment to deliver
  // events whose backoff has passed. Never awaited by the page.
  void operationEvents.flush();

  const sync = res.data.provider_sync;
  return {
    ok: true,
    operations: res.data.operations === true,
    eligible: res.data.operations_eligible === true,
    reconnectRequired: res.data.reconnect_required === true,
    capacity: res.data.capacity,
    // Absent on a server that predates direct sync: the extension keeps to
    // the report there rather than calling a route that does not exist.
    providerSync: sync && typeof sync === 'object'
      ? { mode: typeof sync.mode === 'string' ? sync.mode : 'off', snapshotVersion: sync.snapshot_version }
      : null,
    // The legacy report stays on unless the server says otherwise.
    fullTelegram: !(res.data.ops_report && res.data.ops_report.full_telegram === false),
  };
}

/*
 * The provider's identifier carries hyphens.
 *
 * This was `^[A-Za-z0-9]{1,32}$`, and it is the production defect: the
 * authenticated Starlink session reports `ACC-8424247-23264-13`, so the guard
 * rejected the one identity the browser can authoritatively obtain — before
 * any request left the worker, which is why the failure showed no LEVANT call
 * at all. Bounded and anchored, matching the server's own rule and
 * `AccountIdentifierResolver::MAX_LENGTH`.
 */
const OPS_IDENTIFIER = /^[A-Za-z0-9][A-Za-z0-9-]{2,63}$/;

/*
 * The device identity fields, as the operations API names them.
 *
 * Built here rather than trusted from the content script wholesale, so the
 * worker sends exactly these four keys and nothing a page could add.
 * `account_reference_id` travels as METADATA — the server never resolves with
 * it, because a transferred device gets a new ACC and the same dish.
 */
function opsIdentityBody(identity) {
  const body = {};
  if (!identity || typeof identity !== 'object') return body;

  const pairs = [
    ['dish_serial_number', identity.dishSerialNumber],
    ['kit_number', identity.kitNumber],
    ['user_terminal_id', identity.userTerminalId],
    ['account_reference_id', identity.accountReferenceId],
  ];
  for (const [key, value] of pairs) {
    if (typeof value === 'string' && OPS_IDENTIFIER.test(value)) body[key] = value;
  }
  return body;
}

/** Does this body carry anything the server can identify a device with? */
function opsHasIdentity(body) {
  return ['dish_serial_number', 'kit_number', 'user_terminal_id'].some((k) => k in body);
}

/*
 * The signed-in logins, as the page read them: raw emails and where each came
 * from. The server parses them; the worker only bounds them, so a page cannot
 * add keys or send something that is not an address-shaped string.
 */
const OPS_ALIAS_SOURCE = /^[a-z_]{1,32}$/;

function opsAliasEvidence(evidence) {
  if (!Array.isArray(evidence)) return null;
  const out = [];
  for (const item of evidence.slice(0, 10)) {
    if (!item || typeof item !== 'object') continue;
    const source = typeof item.source === 'string' && OPS_ALIAS_SOURCE.test(item.source) ? item.source : null;
    const email = typeof item.email === 'string' && item.email.length <= 254 ? item.email : null;
    if (source && email) out.push({ source, email });
  }
  return out;
}

/*
 * Which LEVANT account the page's evidence names, for the LEVANT panel.
 *
 * The same evidence a reservation sends, bounded the same way, and the login
 * is required: the page never names the account, and the answer is rebuilt
 * here from known keys only, so the panel is handed nothing the server did
 * not say. Reads only — nothing is reserved or recorded.
 */
const OPS_CONTEXT_TEXT_MAX = 255;

/** LEVANT's two packages. Anything else from the answer is not a plan. */
const OPS_PLAN_PACKAGES = new Set(['100gb', 'unlimited']);
const OPS_PLAN_SOURCES = new Set(['financial_value', 'package_snapshot', 'none']);
const opsPlanPackage = (value) => (typeof value === 'string' && OPS_PLAN_PACKAGES.has(value) ? value : null);
/** How LEVANT says a «تغيير الباقة» request is held for Starlink (PlanChangeExecutionService). */
const OPS_PLAN_HOLDS = new Set(['in_progress', 'unresolved', 'scheduled', 'verified']);

const OPS_DATA_BLOCK_STATES = new Set(['matches', 'differs', 'not_comparable']);
const OPS_DATA_BLOCK_REASONS = new Set(['recurring_blocks_differ', 'levant_has_no_configuration', 'provider_has_no_pool', 'provider_unread', 'block_product_unmapped']);
const OPS_DATA_BLOCK_FAMILIES = new Set(['local_priority', 'global_priority']);

/** LEVANT's data-block comparison, rebuilt: its words, sizes and counts only. */
function opsDataBlocksComparison(raw) {
  const c = opsObject(raw);
  if (!c || !OPS_DATA_BLOCK_STATES.has(c.state)) return null;
  const size = (v) => (Number.isSafeInteger(v) && v > 0 ? v : null);
  const levant = opsObject(c.levant);
  const provider = opsObject(c.provider);
  return {
    state: c.state,
    reason: OPS_DATA_BLOCK_REASONS.has(c.reason) ? c.reason : null,
    levant: levant && Array.isArray(levant.blocks) ? {
      blocks: levant.blocks.slice(0, 8).map(opsObject).filter(Boolean)
        .map((b) => ({ size_gb: size(b.size_gb), quantity: Number.isInteger(b.quantity) && b.quantity >= 0 ? b.quantity : 0 })),
    } : null,
    provider: provider ? {
      data_pool_id: opsPoolId(provider.data_pool_id),
      family: OPS_DATA_BLOCK_FAMILIES.has(provider.family) ? provider.family : null,
      recurring: (Array.isArray(provider.recurring) ? provider.recurring : []).slice(0, 20).map(opsObject).filter(Boolean)
        .map((b) => ({
          product_id: typeof b.product_id === 'string' && OPS_POOL_PRODUCT.test(b.product_id) ? b.product_id : null,
          size_gb: size(b.size_gb),
          units: Number.isInteger(b.units) && b.units >= 0 ? b.units : 0,
        })),
    } : null,
  };
}

function opsAccountContextView(account) {
  if (!account || typeof account !== 'object' || typeof account.account_number !== 'string') return null;
  const details = account.details && typeof account.details === 'object' ? account.details : null;
  const financial = details && details.financial && typeof details.financial === 'object' ? details.financial : null;
  const plan = details && opsObject(details.plan);
  const openPlanChange = details && opsObject(details.open_plan_change);
  const openCurrent = openPlanChange ? opsPlanPackage(openPlanChange.current_package) : null;
  const openTarget = openPlanChange ? opsPlanPackage(openPlanChange.target_package) : null;
  const openBlocks = openPlanChange ? opsDataBlockRequest(openPlanChange.data_blocks) : null;
  const openRecurring = !!(openBlocks && openBlocks.kind === 'recurring' && openBlocks.current
    && Number.isSafeInteger(openPlanChange.current_configuration_id) && Number.isSafeInteger(openPlanChange.target_configuration_id)
    && openPlanChange.current_configuration_id !== openPlanChange.target_configuration_id);
  const commercialOpen = openPlanChange && Number.isSafeInteger(openPlanChange.current_plan_id) && openPlanChange.current_plan_id > 0
    && Number.isSafeInteger(openPlanChange.target_plan_id) && openPlanChange.target_plan_id > 0
    && (openPlanChange.current_plan_id !== openPlanChange.target_plan_id || openRecurring)
    && openPlanChange.commercial_selection && openPlanChange.commercial_selection.plan_id === openPlanChange.target_plan_id
    && typeof openPlanChange.current_plan_name === 'string' && typeof openPlanChange.target_plan_name === 'string';
  return {
    account_number: opsText(account.account_number, OPS_CONTEXT_TEXT_MAX),
    details: details ? {
      account_name: opsText(details.account_name, OPS_CONTEXT_TEXT_MAX),
      service_status: opsText(details.service_status, OPS_CONTEXT_TEXT_MAX),
      // What LEVANT RECORDED, and from where — never Starlink's plan. A LEVANT
      // that does not send the key at all (older than 0.10.3's server) is
      // left without it: "not reported" is not "withheld from you", which is
      // what a null says.
      ...(Object.prototype.hasOwnProperty.call(details, 'plan') ? {
        plan: plan ? {
          ...(Object.prototype.hasOwnProperty.call(plan, 'commercial_plan_id') ? {
            commercial_plan_id: Number.isSafeInteger(plan.commercial_plan_id) && plan.commercial_plan_id > 0 ? plan.commercial_plan_id : null,
            commercial_plan_name: opsText(plan.commercial_plan_name, OPS_CONTEXT_TEXT_MAX),
          } : {}),
          package: opsPlanPackage(plan.package),
          source: typeof plan.source === 'string' && OPS_PLAN_SOURCES.has(plan.source) ? plan.source : 'none',
        } : null,
      } : {}),
      // The server's reviewed-signature plan match (0.20.1). It is the
      // AUTHORITATIVE plan comparison the panel shows; dropping it here once let
      // the panel fall back to a cruder guess that could read a different plan
      // as matched. Absent from an older server; null when LEVANT withheld it.
      ...(Object.prototype.hasOwnProperty.call(details, 'fixed_plan_match') ? {
        fixed_plan_match: opsFixedPlanMatch(details.fixed_plan_match),
      } : {}),
      payment_due_date: opsText(details.payment_due_date, OPS_CONTEXT_TEXT_MAX),
      last_synced_at: opsText(details.last_synced_at, OPS_CONTEXT_TEXT_MAX),
      financial: financial ? {
        status: opsText(financial.status, OPS_CONTEXT_TEXT_MAX),
        value_amount: opsText(financial.value_amount, OPS_CONTEXT_TEXT_MAX),
        plan_sell_price: financial.plan_sell_price
          && typeof financial.plan_sell_price.amount === 'string' && financial.plan_sell_price.amount.length <= 64 && /^\d+(?:\.\d+)?$/.test(financial.plan_sell_price.amount)
          && typeof financial.plan_sell_price.currency === 'string' && /^[A-Z]{3}$/.test(financial.plan_sell_price.currency)
          ? { amount: opsText(financial.plan_sell_price.amount, 64), currency: financial.plan_sell_price.currency } : null,
        // Read from LEVANT, never sent: named apart from the outbound key the
        // client may never use.
        mailbox: opsText(financial.billing_account, OPS_CONTEXT_TEXT_MAX),
      } : null,
      open_plan_change: openPlanChange && (commercialOpen || (openCurrent && openTarget && openCurrent !== openTarget)) ? {
        reference: opsText(openPlanChange.reference, 32),
        ...(commercialOpen ? {
          current_plan_id: openPlanChange.current_plan_id, target_plan_id: openPlanChange.target_plan_id,
          current_plan_name: opsText(openPlanChange.current_plan_name, 120), target_plan_name: opsText(openPlanChange.target_plan_name, 120),
          ...(openRecurring ? { current_configuration_id: openPlanChange.current_configuration_id, target_configuration_id: openPlanChange.target_configuration_id } : {}),
          // A data-block request's blocks, LEVANT's words checked for shape
          // (0.17.0): what the worker compares its read against.
          ...(openBlocks && (openBlocks.kind === 'switch' || openRecurring) ? { data_blocks: openBlocks } : {}),
        } : { current_package: openCurrent, target_package: openTarget }),
        ...(openPlanChange.commercial_selection && Number.isInteger(openPlanChange.commercial_selection.plan_id)
          && ['immediate', 'next_cycle'].includes(openPlanChange.commercial_selection.plan_change_timing) ? {
          commercial_selection: {
            plan_id: openPlanChange.commercial_selection.plan_id,
            plan_change_timing: openPlanChange.commercial_selection.plan_change_timing,
            ...(Number.isSafeInteger(openPlanChange.commercial_selection.configuration_id) && openPlanChange.commercial_selection.configuration_id > 0
              ? { configuration_id: openPlanChange.commercial_selection.configuration_id } : {}),
          },
        } : {}),
        // The revision the claim must name, and whether Starlink was already
        // asked to make the change (0.10.5). Absent from an older server.
        revision: Number.isInteger(openPlanChange.revision) && openPlanChange.revision >= 0 ? openPlanChange.revision : null,
        execution: OPS_PLAN_HOLDS.has(openPlanChange.execution) ? openPlanChange.execution : null,
      } : null,
      // LEVANT's stored serial / KIT / UT against the page's, as LEVANT
      // compared them (0.10.6). Absent from an older server.
      ...(Object.prototype.hasOwnProperty.call(details, 'device_comparison') ? {
        device_comparison: opsDeviceComparison(details.device_comparison),
      } : {}),
      // Every provider-backed field, as Provider Sync decides it (0.10.10).
      // Absent from an older server; null when LEVANT withheld it.
      ...(Object.prototype.hasOwnProperty.call(details, 'convergence') ? {
        convergence: opsConvergence(details.convergence),
      } : {}),
      // A Priority line's blocks beside the configuration LEVANT sold it
      // (0.16.0). Absent from an older server; null when withheld.
      ...(Object.prototype.hasOwnProperty.call(details, 'data_blocks') ? {
        data_blocks: opsDataBlocksComparison(details.data_blocks),
      } : {}),
    } : null,
  };
}

const OPS_CONVERGENCE_STATES = new Set(['synced', 'mismatch', 'review', 'unknown']);
const OPS_CONVERGENCE_FIELD_STATES = new Set(['same', 'different', 'review', 'unknown', 'not_reported']);
const OPS_CONVERGENCE_FIELDS = [
  'account_number', 'account_name', 'acc', 'serial', 'kit', 'ut', 'plan', 'commercial_plan',
  'service_status', 'payment_due_date', 'payment_date', 'provider_alias', 'device_type', 'billing_account',
];
const OPS_CONVERGENCE_REASON = /^[a-z0-9_]{1,48}$/;

/**
 * LEVANT's verdict, rebuilt from the known fields and states only. Anything
 * else — a state this build does not know, a field it does not name — is
 * left out, and an account state it does not know is `unknown`: never a
 * guessed «متزامن».
 */
function opsConvergence(raw) {
  const c = opsObject(raw);
  if (!c) return null;
  const fields = opsObject(c.fields) || {};
  const out = {};
  for (const key of OPS_CONVERGENCE_FIELDS) {
    const f = opsObject(fields[key]);
    if (!f || !OPS_CONVERGENCE_FIELD_STATES.has(f.state)) continue;
    const hidden = f.values_hidden === true;
    out[key] = {
      state: f.state,
      reason: typeof f.reason === 'string' && OPS_CONVERGENCE_REASON.test(f.reason) ? f.reason : null,
      values_hidden: hidden,
      provider: hidden ? null : opsText(f.provider, OPS_CONTEXT_TEXT_MAX),
      levant: hidden ? null : opsText(f.levant, OPS_CONTEXT_TEXT_MAX),
    };
  }
  return {
    state: OPS_CONVERGENCE_STATES.has(c.state) ? c.state : 'unknown',
    reason: typeof c.reason === 'string' && OPS_CONVERGENCE_REASON.test(c.reason) ? c.reason : null,
    fields: out,
  };
}

const OPS_FIXED_PLAN_STATES = new Set(['matched', 'unknown', 'ambiguous', 'unmatched', 'held']);
const OPS_FIXED_PLAN_COMPARISONS = new Set(['same', 'different', 'unknown']);
const OPS_FIXED_PLAN_MODES = new Set(['off', 'shadow', 'live']);

/**
 * The server's reviewed-signature plan match, rebuilt from the known fields
 * only. A state or comparison this build does not know stays `unknown`, and an
 * id that is not a positive integer is null — never a fabricated `matched` or
 * `same`, so missing data can only read as "unknown", never as agreement.
 */
function opsFixedPlanMatch(raw) {
  const m = opsObject(raw);
  if (!m) return null;
  const planId = Number.isSafeInteger(m.commercial_plan_id) && m.commercial_plan_id > 0 ? m.commercial_plan_id : null;
  // A valid status word cannot prove identity when its ID is missing or bad.
  // Preserve the field as unknown rather than dropping it into legacy fallback.
  const invalidMatch = m.state === 'matched' && planId === null;
  return {
    state: !invalidMatch && OPS_FIXED_PLAN_STATES.has(m.state) ? m.state : 'unknown',
    reason: typeof m.reason === 'string' && OPS_CONVERGENCE_REASON.test(m.reason) ? m.reason : null,
    commercial_plan_id: planId,
    commercial_plan_name: opsText(m.commercial_plan_name, OPS_CONTEXT_TEXT_MAX),
    comparison: !invalidMatch && OPS_FIXED_PLAN_COMPARISONS.has(m.comparison) ? m.comparison : 'unknown',
    mode: OPS_FIXED_PLAN_MODES.has(m.mode) ? m.mode : 'off',
  };
}

const OPS_DEVICE_FIELDS = ['serial', 'kit', 'ut'];
const OPS_DEVICE_FIELD_STATES = new Set(['same', 'different', 'unknown']);

/** Rebuilt from the three known fields and their three states; nothing else is handed on. */
function opsDeviceComparison(raw) {
  const c = opsObject(raw);
  const fields = c && opsObject(c.fields);
  if (!fields) return null;
  const out = {};
  for (const key of OPS_DEVICE_FIELDS) {
    const f = opsObject(fields[key]) || {};
    out[key] = {
      state: OPS_DEVICE_FIELD_STATES.has(f.state) ? f.state : 'unknown',
      provider: opsText(f.provider, OPS_CONTEXT_TEXT_MAX),
      stored: opsText(f.stored, OPS_CONTEXT_TEXT_MAX),
    };
  }
  // The server's word on whether the page's dish is the recorded one; never inferred here.
  return { physical_match: c.physical_match === true, fields: out };
}

/** The SELECTED line's product, raw and bounded; LEVANT says which plan it is. */
function opsPlanEvidence(plan) {
  const p = opsObject(plan);
  if (!p) return {};
  const body = {};
  const id = opsText(p.productId, 128);
  const description = opsText(p.productDescription, OPS_CONTEXT_TEXT_MAX);
  if (id) body.product_id = id;
  if (description) body.product_description = description;
  return body;
}

async function handleOpsAccountContext({ identity, aliasEvidence, plan, offered, snapshot }) {
  const aliases = opsAliasEvidence(aliasEvidence);
  const offeredProducts = offered === undefined ? undefined : opsOfferedProducts(offered);
  if (aliases === null || offeredProducts === null) {
    return { ok: false, error: 'bad_request', retryable: false, message: EXT_STRINGS.ops_generic_failure };
  }
  const res = await opsRequest('POST', '/api/starlink/operations/account-context', {
    ...opsIdentityBody(identity),
    ...opsPlanEvidence(plan),
    ...(offeredProducts ? { offered_products: offeredProducts } : {}),
    // The whole page read, for LEVANT to judge «متزامن» with Provider Sync's
    // own decision (0.10.10). Only when the workspace has one.
    ...(opsObject(snapshot) ? { provider_snapshot: opsSnapshotEvidence(snapshot) } : {}),
    alias_evidence: aliases,
  });
  if (!res.ok) return res;
  const account = opsAccountContextView(res.data.account);
  if (!account || !account.account_number) {
    return { ok: false, error: 'unexpected_response', retryable: false, message: EXT_STRINGS.ops_generic_failure };
  }
  const live = opsObject(res.data.provider_plan);
  return {
    ok: true,
    account,
    // The product LEVANT's answer is about, beside its package: a plan change
    // binds the two to the line's own product from this echo (0.10.7) — and
    // how LEVANT knows it, the server's word alone (0.10.8).
    providerPlan: live ? { productId: opsText(live.product_id, 128), package: opsPlanPackage(live.package), source: opsProductPlanSource(live.source),
      ...(Number.isSafeInteger(live.commercial_plan_id) && live.commercial_plan_id > 0 ? {
        commercialPlanId: live.commercial_plan_id, commercialPlanName: opsText(live.commercial_plan_name, 120),
      } : {}),
    } : null,
    ...(offeredProducts ? { offeredPlans: opsOfferedPlans(res.data.offered_plans, offeredProducts) } : {}),
  };
}

const OPS_OFFERED_MAX = 24;
const OPS_PRODUCT_ID = /^[a-z0-9][a-z0-9-]{0,127}$/;

/**
 * The products Starlink offers a Standby line, raw and bounded, for LEVANT to
 * name (0.10.6). A product whose id is not an id is left out — it can then be
 * no target — rather than sinking the whole question; anything that is not a
 * list of at most OPS_OFFERED_MAX is refused.
 */
function opsOfferedProducts(offered) {
  if (!Array.isArray(offered) || offered.length > OPS_OFFERED_MAX) return null;
  const out = [];
  for (const item of offered) {
    const o = opsObject(item);
    if (!o || typeof o.productId !== 'string' || !OPS_PRODUCT_ID.test(o.productId)) continue;
    const description = opsText(o.productDescription, OPS_CONTEXT_TEXT_MAX);
    out.push({ product_id: o.productId, product_description: description });
  }
  return out;
}

/**
 * LEVANT's answer, kept only for the products asked about: one of its two
 * packages or null, and how the server knows it — a map the evaluator reads
 * with `hasOwnProperty`.
 */
function opsOfferedPlans(plans, asked) {
  if (!Array.isArray(plans)) return null;
  const askedIds = new Set(asked.map((p) => p.product_id));
  const out = {};
  for (const item of plans) {
    const p = opsObject(item);
    if (!p || typeof p.product_id !== 'string' || !askedIds.has(p.product_id)) continue;
    out[p.product_id] = {
      package: opsPlanPackage(p.package),
      source: opsProductPlanSource(p.source),
      ...(Number.isInteger(p.commercial_plan_id) && p.commercial_plan_id > 0 ? { commercial_plan_id: p.commercial_plan_id } : {}),
    };
  }
  return out;
}

/*
 * How the SERVER knows a product's package (0.10.8): `known_product_id` is the
 * only basis for a provider write; `description` is shown and compared. Any
 * other value — or none, from an older server — is `unknown`, never trusted.
 */
const OPS_PRODUCT_PLAN_SOURCES = new Set(['known_product_id', 'description', 'unknown', 'commercial_mapping']);
const opsProductPlanSource = (value) => (OPS_PRODUCT_PLAN_SOURCES.has(value) ? value : 'unknown');

/*
 * «تغيير الباقة»: the grant LEVANT must give before the ONE Starlink write
 * (0.10.5), and what Starlink answered. The page names the request it
 * confirmed — reference, revision, pair — and the evidence of the account it
 * is on; LEVANT decides under the request's lock. Every field is rebuilt
 * here from known keys; the answer is reduced to what the flow needs.
 */
const OPS_PLAN_REFERENCE = /^[A-Za-z0-9-]{1,32}$/;
const OPS_PLAN_OUTCOMES = new Set(['verified', 'refused', 'verification_unknown', 'scheduled']);

async function handleOpsPlanChangeClaim({ identity, aliasEvidence, serviceLineId, request, products }) {
  const aliases = opsAliasEvidence(aliasEvidence);
  const r = opsObject(request);
  const current = r ? opsPlanPackage(r.current_package) : null;
  const target = r ? opsPlanPackage(r.target_package) : null;
  // A change of a Priority line's monthly blocks keeps its plan and its
  // product (0.17.0): the one case where both are named twice, and only with
  // two distinct configurations. LEVANT decides again under its lock.
  const blocks = r ? opsDataBlockRequest(r.data_blocks) : null;
  const recurring = !!(blocks && blocks.kind === 'recurring' && Number.isSafeInteger(r.current_configuration_id)
    && Number.isSafeInteger(r.target_configuration_id) && r.current_configuration_id !== r.target_configuration_id);
  const commercial = r && Number.isSafeInteger(r.current_plan_id) && r.current_plan_id > 0
    && Number.isSafeInteger(r.target_plan_id) && r.target_plan_id > 0 && (r.current_plan_id !== r.target_plan_id || recurring)
    && r.commercial_selection && r.commercial_selection.plan_id === r.target_plan_id;
  // The two products the write names (0.10.8): LEVANT checks each is an id it
  // knows as the confirmed pair before it grants anything.
  const p = opsObject(products);
  const currentProduct = p && typeof p.currentProductId === 'string' && OPS_PRODUCT_ID.test(p.currentProductId) ? p.currentProductId : null;
  const targetProduct = p && typeof p.targetProductId === 'string' && OPS_PRODUCT_ID.test(p.targetProductId) ? p.targetProductId : null;
  const subscriptionReferenceId = p && typeof p.subscriptionReferenceId === 'string' && OPS_IDENTIFIER.test(p.subscriptionReferenceId) ? p.subscriptionReferenceId : null;
  const pinnedServiceLineId = typeof serviceLineId === 'string' && OPS_IDENTIFIER.test(serviceLineId) ? serviceLineId : null;
  if (aliases === null || !r || typeof r.reference !== 'string' || !OPS_PLAN_REFERENCE.test(r.reference)
    || !Number.isInteger(r.revision) || r.revision < 0 || (!commercial && (!current || !target || current === target))
    || !currentProduct || !targetProduct || (currentProduct === targetProduct) !== recurring || !subscriptionReferenceId || !pinnedServiceLineId) {
    return { ok: false, error: 'bad_request', retryable: false, message: EXT_STRINGS.ops_generic_failure };
  }
  const res = await opsRequest('POST', '/api/starlink/operations/plan-change/executions', {
    ...opsIdentityBody(identity),
    alias_evidence: aliases,
    request_reference: r.reference,
    command_revision: r.revision,
    ...(commercial ? { current_plan_id: r.current_plan_id, target_plan_id: r.target_plan_id } : { current_package: current, target_package: target }),
    ...(commercial ? { eligibility: {
      observed_at: opsText(p.eligibility && p.eligibility.observed_at, 40),
      timing: p.eligibility && ['immediate', 'next_cycle'].includes(p.eligibility.timing) ? p.eligibility.timing : null,
      effective_at: opsText(p.eligibility && p.eligibility.effective_at, 40),
      active: opsFlag(p.eligibility && p.eligibility.active),
      is_paused: opsFlag(p.eligibility && p.eligibility.is_paused),
      is_suspended: opsFlag(p.eligibility && p.eligibility.is_suspended),
      pending_product_id: opsText(p.eligibility && p.eligibility.pending_product_id, 128),
      delayed_product_id: opsText(p.eligibility && p.eligibility.delayed_product_id, 128),
      // A data-block request's pool as the line read it (null: none).
      ...(blocks && p.eligibility && Object.prototype.hasOwnProperty.call(p.eligibility, 'data_pool_id')
        ? { data_pool_id: opsPoolId(p.eligibility.data_pool_id) } : {}),
    } } : {}),
    current_product_id: currentProduct,
    target_product_id: targetProduct,
    service_line_id: pinnedServiceLineId,
    subscription_reference_id: subscriptionReferenceId,
    // Starlink's words, raw and bounded: LEVANT classifies by them as
    // account-context does. They decide nothing about trust — a known id
    // ignores them, and a product named only by them is never written to.
    current_product_description: opsText(p.currentDescription, OPS_CONTEXT_TEXT_MAX),
    target_product_description: opsText(p.targetDescription, OPS_CONTEXT_TEXT_MAX),
  });
  if (!res.ok) return res;
  const e = opsObject(res.data.execution);
  if (!e || typeof e.id !== 'string' || !OPS_SYNC_UUID.test(e.id) || typeof e.correlation_id !== 'string'
    || !OPS_SYNC_UUID.test(e.correlation_id) || e.state !== 'claimed') {
    return { ok: false, error: 'unexpected_response', retryable: false, message: EXT_STRINGS.ops_generic_failure };
  }
  // A data-block grant names what may be written: LEVANT's blocks, checked
  // here for shape — a grant that is not one is no grant.
  const grant = opsObject(e.data_blocks);
  let dataBlocks = null;
  // A grant this worker will not carry is handed back as `refused` — nothing
  // was sent — or the request would stay held by a write nobody makes.
  const handBack = async () => {
    await handleOpsPlanChangeResult({ executionId: e.id, outcome: 'refused', details: {} });
    return { ok: false, error: 'unexpected_response', retryable: false, message: EXT_STRINGS.ops_generic_failure };
  };
  if (grant) {
    const granted = opsDataBlockRequest({ kind: grant.kind === 'data_block_recurring' ? 'recurring' : grant.kind === 'data_block_switch' ? 'switch' : null, target: grant.blocks });
    if (!granted || !blocks || granted.kind !== blocks.kind || typeof grant.base_product_id !== 'string' || !OPS_POOL_PRODUCT.test(grant.base_product_id)) {
      return handBack();
    }
    dataBlocks = { kind: granted.kind, baseProductId: grant.base_product_id, dataPoolId: opsPoolId(grant.data_pool_id), blocks: granted.target };
  } else if (blocks) {
    return handBack();
  }
  return { ok: true, execution: { id: e.id, correlationId: e.correlation_id.toLowerCase(), state: e.state, ...(dataBlocks ? { dataBlocks } : {}) } };
}

/**
 * A data-block request or grant, rebuilt (0.17.0): its kind and blocks by
 * product, counts 0–40 (Starlink's own client refuses more), at least one
 * above zero — or null.
 */
function opsDataBlockRequest(raw) {
  const d = opsObject(raw);
  if (!d || !['switch', 'recurring'].includes(d.kind)) return null;
  const list = (items) => (Array.isArray(items) && items.length > 0 && items.length <= 8
    && items.every((b) => opsObject(b) && typeof b.product_id === 'string' && OPS_POOL_PRODUCT.test(b.product_id) && Number.isInteger(b.count) && b.count >= 0 && b.count <= 40)
    ? items.map((b) => ({ product_id: b.product_id, count: b.count })) : null);
  const target = list(d.target);
  if (!target || !target.some((b) => b.count > 0)) return null;
  if (d.kind === 'switch') return { kind: 'switch', target };
  const current = Object.prototype.hasOwnProperty.call(d, 'current') ? list(d.current) : null;
  return current || !Object.prototype.hasOwnProperty.call(d, 'current') ? { kind: 'recurring', target, ...(current ? { current } : {}) } : null;
}

async function handleOpsPlanChangeResult({ executionId, outcome, details }) {
  if (typeof executionId !== 'string' || !OPS_SYNC_UUID.test(executionId) || !OPS_PLAN_OUTCOMES.has(outcome)) {
    return { ok: false, error: 'bad_request', retryable: false, message: EXT_STRINGS.ops_generic_failure };
  }
  const d = opsObject(details) || {};
  const body = { outcome };
  const kept = {};
  if (Number.isInteger(d.http_status) && d.http_status >= 100 && d.http_status <= 599) kept.http_status = d.http_status;
  if (Array.isArray(d.provider_error_codes)) {
    const codes = d.provider_error_codes.filter((c) => typeof c === 'string' && OPS_EVENT_CODE.test(c)).slice(0, 5);
    if (codes.length) kept.provider_error_codes = codes;
  }
  if (Object.keys(kept).length) body.details = kept;
  const res = await opsRequest('POST', `/api/starlink/operations/plan-change/executions/${encodeURIComponent(executionId.toLowerCase())}/result`, body);
  if (!res.ok) return res;
  const e = opsObject(res.data.execution);
  return { ok: true, state: e && typeof e.state === 'string' ? e.state : null };
}

/** Save only product facts parsed from Starlink's read-only change-options response. */
async function handleOpsProviderProductsCapture({ products }) {
  if (!Array.isArray(products) || products.length === 0 || products.length > 32) {
    return { ok: false, error: 'bad_request', retryable: false, message: EXT_STRINGS.ops_generic_failure };
  }
  const captured = [];
  for (const raw of products) {
    const item = opsObject(raw);
    if (!item || typeof item.productId !== 'string' || !/^[a-z]{2}-[a-z0-9][a-z0-9-]{0,124}$/.test(item.productId)) continue;
    captured.push({
      product_id: item.productId,
      name: opsText(item.name, 255),
      description: opsText(item.description, 300),
      currency: typeof item.currency === 'string' && /^[A-Z]{3}$/.test(item.currency) ? item.currency : null,
      // A data block's size and role, from the same read: evidence for the
      // person who classifies it on LEVANT, never a type (0.16.0).
      // Within LEVANT's own bound (1e14): one oversized value would refuse
      // the whole batch.
      ...(Number.isSafeInteger(item.dataAmountBytes) && item.dataAmountBytes > 0 && item.dataAmountBytes <= 1e14 ? { data_amount_bytes: item.dataAmountBytes } : {}),
      ...(['base', 'recurring_block', 'top_up'].includes(item.dataRole) ? { data_role: item.dataRole } : {}),
    });
  }
  if (captured.length === 0) return { ok: true, captured: 0 };
  const res = await opsRequest('POST', '/api/starlink/operations/provider-products/catalog-capture', { products: captured });
  if (!res.ok) return res;
  const count = res.data && Number.isInteger(res.data.captured) ? res.data.captured : null;
  return count === null
    ? { ok: false, error: 'unexpected_response', retryable: false, message: EXT_STRINGS.ops_generic_failure }
    : { ok: true, captured: count };
}

async function handleOpsReserveBilling({ identity, billingDay, aliasEvidence }) {
  const day = Number(billingDay);
  if (!Number.isInteger(day) || day < 1 || day > 31) {
    return { ok: false, error: 'bad_request', retryable: false, message: EXT_STRINGS.ops_generic_failure };
  }

  /*
   * The company login names the account; the device, when there is one, is
   * validation. A request carrying the logins needs no device at all — an
   * account whose dish Starlink has not reported yet still gets its mailbox.
   */
  const aliases = opsAliasEvidence(aliasEvidence);
  const body = opsIdentityBody(identity);
  if (aliases !== null) {
    body.alias_evidence = aliases;
  } else if (!opsHasIdentity(body)) {
    return { ok: false, error: 'bad_request', retryable: false, message: EXT_STRINGS.ops_device_unidentified };
  }

  /*
   * The device and the billing day. That is the entire payload.
   *
   * There is deliberately no `billing_account` — the server chooses the
   * mailbox, and refuses the parameter outright if one is sent. A browser can
   * see one account; it was never in a position to make that choice.
   *
   * And deliberately no LEVANT account id: the client sends what the provider
   * says the terminal IS, and the server decides which account that is, inside
   * the caller's own scope. Moving that decision into a folder every employee
   * unzips would move the trust boundary with it.
   */
  const res = await opsRequest('POST', '/api/starlink/billing-account/reservations', {
    ...body,
    billing_day: day,
  });
  if (!res.ok) return res;

  return {
    ok: true,
    outcome: res.data.outcome,
    reservationId: res.data.reservation_id || null,
    billingAccount: res.data.billing_account,
    billingEmail: res.data.billing_email,
    expiresAt: res.data.expires_at || null,
    capacity: res.data.capacity,
  };
}

/** Read-only binding check. Expected mailbox is a comparison, never allocation input. */
async function handleOpsVerifyBillingAllocation({ identity, billingDay, aliasEvidence, expectedBillingEmail, expectedOutcome, reservationId }) {
  const day = Number(billingDay);
  const email = typeof expectedBillingEmail === 'string' ? expectedBillingEmail.trim().toLowerCase() : '';
  const reserved = expectedOutcome === 'reserved';
  if (!Number.isInteger(day) || day < 1 || day > 31
      || !/^bg-\d{1,2}(?:-\d{2})?@shamstar\.site$/.test(email)
      || !['reserved', 'already_assigned'].includes(expectedOutcome)
      || (reserved ? typeof reservationId !== 'string' || !reservationId : reservationId != null)) {
    return { ok: false, verified: false, error: 'bad_request', retryable: false, message: EXT_STRINGS.ops_generic_failure };
  }
  const aliases = opsAliasEvidence(aliasEvidence);
  const body = opsIdentityBody(identity);
  if (aliases !== null) body.alias_evidence = aliases;
  else if (!opsHasIdentity(body)) return { ok: false, verified: false, error: 'bad_request', retryable: false, message: EXT_STRINGS.ops_device_unidentified };
  const res = await opsRequest('POST', '/api/starlink/billing-account/verify', {
    ...body, billing_day: day, expected_billing_email: email,
    expected_outcome: expectedOutcome, reservation_id: reservationId || null,
  });
  if (!res.ok) return res;
  const data = res.data;
  if (data?.verified !== true || data.outcome !== expectedOutcome || data.billing_email !== email
      || (data.reservation_id || null) !== (reservationId || null)
      || (reserved && !['active', 'committed'].includes(data.reservation_state))) {
    return { ok: false, verified: false, error: 'allocation_verification_failed', retryable: false, message: EXT_STRINGS.ops_generic_failure };
  }
  // No financial metadata or account-list fields are relayed to the page.
  return { ok: true, verified: true, reservation_state: data.reservation_state || null };
}

function opsReservationPath(reservationId) {
  return `/api/starlink/billing-account/reservations/${encodeURIComponent(reservationId)}`;
}

async function handleOpsCommitBilling({ reservationId }) {
  if (typeof reservationId !== 'string' || reservationId === '') {
    return { ok: false, error: 'bad_request', retryable: false, message: EXT_STRINGS.ops_generic_failure };
  }
  return opsRequest('POST', `${opsReservationPath(reservationId)}/commit`);
}

/** Why a slot is given back — a closed list the server records, never text. */
const OPS_RELEASE_REASONS = new Set(['keep_starlink_mailbox', 'provider_write_failed']);

async function handleOpsReleaseBilling({ reservationId, reason }) {
  if (typeof reservationId !== 'string' || reservationId === '') {
    return { ok: false, error: 'bad_request', retryable: false, message: EXT_STRINGS.ops_generic_failure };
  }
  const query = OPS_RELEASE_REASONS.has(reason) ? `?reason=${reason}` : '';
  return opsRequest('DELETE', opsReservationPath(reservationId) + query);
}

async function handleOpsSendReport({ message, identity }) {
  if (typeof message !== 'string' || message.trim() === '') {
    return { ok: false, error: 'bad_request', retryable: false, message: EXT_STRINGS.ops_generic_failure };
  }

  // No chat id, no thread id, no token. The destination is server
  // configuration, and the server refuses the parameters if a client sends
  // them anyway.
  //
  // The account a report names is authorised by the server, so the identity
  // travels the same way it does for billing: the device, never the provider's
  // account reference. Naming the account is optional; naming the WRONG one is
  // a refusal, which is how a completed run used to end in "no matching
  // account" after the report leg reported the login's first account.
  return opsRequest('POST', '/api/starlink/operations/report', {
    message,
    ...opsIdentityBody(identity),
  });
}

/*
 * Direct sync: the snapshot the page read, rebuilt key by key.
 *
 * Rebuilt rather than forwarded, so the body carries exactly the evidence
 * fields and nothing a page could add — in particular none of the values the
 * server derives (the operational number, the device type, a plan value, a
 * status). The server refuses those anyway; this keeps them from ever leaving.
 * Values are only bounded here; what they mean is decided on the server.
 */
const OPS_SYNC_UUID = /^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i;
const OPS_SYNC_READ_SOURCES = new Set(['signed_in_user', 'account', 'account_contact', 'service_line', 'billing', 'billing_contacts']);
const OPS_SYNC_REASON = /^[a-z0-9_:.-]{1,64}$/;

function opsText(value, max) {
  return typeof value === 'string' && value.length <= max ? value : null;
}

function opsFlag(value) {
  return typeof value === 'boolean' ? value : null;
}

function opsObject(value) {
  return value && typeof value === 'object' && !Array.isArray(value) ? value : null;
}

/**
 * The account's suspension categories as read (0.22.0): integers, or null with
 * the read's failure. Absent when the snapshot carries none, so LEVANT can tell
 * "not asked" from "nothing held".
 */
function opsSuspensionsEvidence(raw) {
  const s = opsObject(raw);
  if (!s) return null;
  const categories = Array.isArray(s.categories) && s.categories.length <= 20 && s.categories.every(Number.isInteger)
    ? s.categories.slice() : null;
  const readError = typeof s.read_error === 'string' && OPS_SYNC_REASON.test(s.read_error) ? s.read_error : null;
  return { categories, read_error: categories === null ? (readError || 'unreadable') : null };
}

function opsSnapshotBody(snapshot) {
  const s = opsObject(snapshot);
  if (!s || typeof s.client_operation_id !== 'string' || !OPS_SYNC_UUID.test(s.client_operation_id)) return null;

  const evidence = opsSnapshotEvidence(s);
  return {
    snapshot_version: evidence.snapshot_version,
    client_operation_id: s.client_operation_id,
    // The recorded operation this sync follows, when it follows one. It
    // decides nothing about the sync; LEVANT uses it only so the change the
    // operation made is not logged again as unexplained.
    correlation_id: typeof s.correlation_id === 'string' && OPS_SYNC_UUID.test(s.correlation_id) ? s.correlation_id : null,
    ...evidence,
  };
}

/**
 * What a snapshot SAYS about Starlink — everything but the operation's own
 * ids. A sync sends it with its ids; the LEVANT panel sends it alone, so
 * LEVANT can say whether the account is synchronized by the sync's own
 * decision (0.10.10). One shape, rebuilt from known keys, for both.
 */
// Preserve observed absence separately from unread or malformed end dates.
function opsStopScheduleEvidence(sub) {
  const out = {};
  if (sub.end_date === null) out.end_date = null;
  else if (typeof sub.end_date === 'string' && /^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d{1,7})?(?:Z|[+-]\d{2}:\d{2})$/.test(sub.end_date)) {
    const ms = Date.parse(sub.end_date);
    const day = Date.parse(sub.end_date.slice(0, 10) + 'T00:00:00Z');
    if (Number.isFinite(ms) && Number.isFinite(day) && new Date(day).toISOString().slice(0, 10) === sub.end_date.slice(0, 10)) out.end_date = new Date(ms).toISOString();
  }
  if (typeof sub.can_resume_service === 'boolean' || sub.can_resume_service === null) out.can_resume_service = sub.can_resume_service;
  return out;
}

function opsSnapshotEvidence(snapshot) {
  const s = opsObject(snapshot) || {};
  const account = opsObject(s.account) || {};
  const line = opsObject(s.service_line);
  const terminal = line && opsObject(line.terminal);
  const subscription = line && opsObject(line.subscription);
  const billing = opsObject(s.billing);
  const contacts = opsObject(s.billing_contacts);
  // Explicit null is evidence that the line has NO pool, not an omitted
  // read. Both provider-sync and account-context need that distinction.
  // A malformed object must not become null and accidentally prove absence.
  const pool = opsObject(s.data_pool) ? opsDataPoolEvidence(s.data_pool) : null;
  const noPool = Object.prototype.hasOwnProperty.call(s, 'data_pool') && s.data_pool === null;


  return {
    snapshot_version: Number.isInteger(s.snapshot_version) ? s.snapshot_version : null,
    extension_version: opsText(s.extension_version, 32),
    observed_at: opsText(s.observed_at, 40),
    account: {
      provider_account_reference: opsText(account.provider_account_reference, 64),
      account_name: opsText(account.account_name, 255),
      account_name_source: opsText(account.account_name_source, 32),
    },
    alias_evidence: opsAliasEvidence(s.alias_evidence) || [],
    service_line: line ? {
      service_line_id: opsText(line.service_line_id, 64),
      account_reference_id: opsText(line.account_reference_id, 64),
      terminal_status: opsText(line.terminal_status, 16),
      terminal: terminal ? {
        dish_serial_number: opsText(terminal.dish_serial_number, 64),
        kit_number: opsText(terminal.kit_number, 64),
        user_terminal_id: opsText(terminal.user_terminal_id, 64),
      } : null,
      subscription: subscription ? {
        product_id: opsText(subscription.product_id, 128),
        product_description: opsText(subscription.product_description, 255),
        ...(Object.prototype.hasOwnProperty.call(subscription, 'subscription_reference_id') ? { subscription_reference_id: opsText(subscription.subscription_reference_id, 64) } : {}),
        ...(Object.prototype.hasOwnProperty.call(subscription, 'delayed_product_id') ? { delayed_product_id: opsText(subscription.delayed_product_id, 128) } : {}),
        ...opsStopScheduleEvidence(subscription),
        active: opsFlag(subscription.active),
        is_suspended: opsFlag(subscription.is_suspended),
        is_paused: opsFlag(subscription.is_paused),
        is_standby: opsFlag(subscription.is_standby),
        is_standby_pending: opsFlag(subscription.is_standby_pending),
        // A Priority line's pool (0.16.0), only when the page asked: a key
        // absent is "not asked", which LEVANT reads apart from "no pool".
        ...(Object.prototype.hasOwnProperty.call(subscription, 'data_pool_id') ? { data_pool_id: opsPoolId(subscription.data_pool_id) } : {}),
        ...(Object.prototype.hasOwnProperty.call(subscription, 'delayed_data_pool_id') ? { delayed_data_pool_id: opsPoolId(subscription.delayed_data_pool_id) } : {}),
        ...(Object.prototype.hasOwnProperty.call(subscription, 'consume_from_pool') ? { consume_from_pool: opsFlag(subscription.consume_from_pool) } : {}),
      } : null,
    } : null,
    ...(noPool ? { data_pool: null } : pool ? { data_pool: pool } : {}),
    ...(opsSuspensionsEvidence(s.suspensions) ? { suspensions: opsSuspensionsEvidence(s.suspensions) } : {}),
    billing: billing ? {
      account_reference: opsText(billing.account_reference, 64),
      billing_day_of_month: Number.isInteger(billing.billing_day_of_month) ? billing.billing_day_of_month : null,
      previous_due_date: opsText(billing.previous_due_date, 40),
      next_due_date: opsText(billing.next_due_date, 40),
    } : null,
    billing_contacts: contacts ? {
      mailboxes: (Array.isArray(contacts.mailboxes) ? contacts.mailboxes : [])
        .filter((m) => typeof m === 'string' && m.length <= 254)
        .slice(0, 20),
    } : null,
    read_errors: (Array.isArray(s.read_errors) ? s.read_errors : [])
      .filter((e) => e && OPS_SYNC_READ_SOURCES.has(e.source) && typeof e.reason === 'string' && OPS_SYNC_REASON.test(e.reason))
      .slice(0, 20)
      .map((e) => ({ source: e.source, reason: e.reason })),
  };
}

const OPS_POOL_ID = /^[A-Za-z0-9][A-Za-z0-9-]{2,63}$/;
const OPS_POOL_PRODUCT = /^[a-z]{2}-[a-z0-9][a-z0-9-]{0,124}$/;
// LEVANT's own ceiling for a byte count (one petabyte).
const OPS_POOL_MAX_BYTES = 1e15;
const opsPoolId = (value) => (typeof value === 'string' && OPS_POOL_ID.test(value) ? value : null);

/**
 * A Priority line's pool as the page read it, rebuilt from known keys (0.16.0)
 * — never forwarded whole. An entry that is not what the read showed turns
 * the whole section into an unread pool: a pool sent with a block left out
 * would compare as a configuration nobody has.
 */
function opsDataPoolEvidence(raw) {
  const pool = opsObject(raw);
  const id = pool ? opsPoolId(pool.data_pool_id) : null;
  if (!id) return null;
  const unread = (reason) => ({ data_pool_id: id, read_error: reason });
  if (typeof pool.read_error === 'string') return unread(OPS_SYNC_REASON.test(pool.read_error) ? pool.read_error : 'unreadable');
  const bytes = (v) => (v === null || v === undefined ? null : Number.isSafeInteger(v) && v >= 0 && v <= OPS_POOL_MAX_BYTES ? v : undefined);
  const count = (v) => (Number.isInteger(v) && v >= 0 && v <= 10000 ? v : undefined);
  const word = (v) => (v === null || v === undefined ? null : typeof v === 'string' && /^[A-Za-z]{1,40}$/.test(v) ? v : undefined);
  const recurring = Array.isArray(pool.recurring) && pool.recurring.length <= 20 ? pool.recurring.map((b) => {
    const o = opsObject(b);
    return o && OPS_POOL_PRODUCT.test(o.product_id || '') ? { product_id: o.product_id, units: count(o.units), unit_bytes: bytes(o.unit_bytes) } : null;
  }) : null;
  const current = Array.isArray(pool.current_cycle) && pool.current_cycle.length <= 40 ? pool.current_cycle.map((b) => {
    const o = opsObject(b);
    return o && OPS_POOL_PRODUCT.test(o.product_id || '') ? {
      product_id: o.product_id, count: count(o.count), bytes: bytes(o.bytes), type: word(o.type),
      starts_at: opsText(o.starts_at, 40), expires_at: opsText(o.expires_at, 40),
    } : null;
  }) : null;
  const usage = bytes(pool.usage_limit_bytes);
  if (!recurring || !current || usage === undefined
    || recurring.some((b) => !b || b.units === undefined || b.unit_bytes === undefined)
    || current.some((b) => !b || b.count === undefined || b.bytes === undefined || b.type === undefined)) {
    return unread('unreadable');
  }
  return {
    data_pool_id: id,
    base_product_id: typeof pool.base_product_id === 'string' && OPS_POOL_PRODUCT.test(pool.base_product_id) ? pool.base_product_id : null,
    data_product_type: typeof pool.data_product_type === 'string' && /^[A-Za-z]{1,16}$/.test(pool.data_product_type) ? pool.data_product_type : null,
    usage_limit_bytes: usage,
    automatic_top_up: opsFlag(pool.automatic_top_up),
    recurring,
    current_cycle: current,
  };
}

async function handleOpsProviderSync({ snapshot, autoSync, reviewedUpgradeConfirmation }) {
  const body = opsSnapshotBody(snapshot);
  if (!body) {
    return { ok: false, error: 'bad_request', retryable: false, message: EXT_STRINGS.ops_generic_failure };
  }
  // An automatic sync names the queue lease it runs under; a manual one does not.
  const lease = autoSync === undefined || autoSync === null ? null : opsObject(autoSync);
  if (autoSync !== undefined && autoSync !== null && !(lease
      && typeof lease.serviceLineId === 'string' && OPS_IDENTIFIER.test(lease.serviceLineId)
      && typeof lease.token === 'string' && OPS_SYNC_UUID.test(lease.token))) {
    return { ok: false, error: 'bad_request', retryable: false, message: EXT_STRINGS.ops_generic_failure };
  }

  // Only the explicit manual flow may present an opaque server review.
  // Never accept plan ids/prices from a page or let an automatic lease confirm.
  if (reviewedUpgradeConfirmation !== undefined && reviewedUpgradeConfirmation !== null) {
    if (lease || typeof reviewedUpgradeConfirmation !== 'string' || !reviewedUpgradeConfirmation
      || reviewedUpgradeConfirmation.length > 8192 || !/^[A-Za-z0-9+/_=-]+$/.test(reviewedUpgradeConfirmation)) {
      return { ok: false, error: 'bad_request', retryable: false, message: EXT_STRINGS.ops_generic_failure };
    }
    body.reviewed_upgrade_confirmation = reviewedUpgradeConfirmation;
  }

  // The operation this sync follows must be in LEVANT BEFORE the sync, or
  // LEVANT finds a change nobody recorded and logs it as nobody's. Deliver
  // what is waiting; if this sync's own operation is still waiting, the sync
  // waits too — nothing is sent, and «مزامنة LEVANT» later carries the same
  // correlation.
  await operationEvents.flush({ eager: true });
  if (body.correlation_id && (await operationEvents.pendingFor(body.correlation_id))) {
    return { ok: false, error: 'operation_event_pending', retryable: false, message: EXT_STRINGS.ops_event_pending };
  }

  // An automatic sync is sent only while its attempt still holds a live lease
  // on an entry of the CURRENT pairing, and with THAT pairing's token: the
  // token and the marker are read in one call (options.js writes them in
  // one), so a re-pair between the check and the request cannot put the
  // next person's token on the first person's sync. Checked last, right
  // before the request, because the event flush above can take seconds.
  let settings = null;
  if (lease) {
    const held = await autoSyncQueue.holds({ serviceLineId: lease.serviceLineId, token: lease.token });
    settings = held ? await settingsForPairing(held.pairing) : null;
    if (!settings) {
      return { ok: false, error: 'auto_sync_superseded', retryable: false, message: EXT_STRINGS.ops_autosync_superseded };
    }
  }

  const res = await opsRequest('POST', '/api/starlink/operations/provider-sync', body, settings);
  void operationEvents.flush();
  if (!res.ok) return res;

  // The structured answer, untouched: the page renders it and never parses
  // a sentence to decide what happened.
  const result = res.data;
  if (result && result.fixed_plan_binding && Object.prototype.hasOwnProperty.call(result.fixed_plan_binding, 'review_confirmation')) {
    result.fixed_plan_binding = { ...result.fixed_plan_binding,
      review_confirmation: OPS_SYNC_RESULT.reviewOffer(result) };
  }
  return { ok: true, result };
}

/*
 * «سجل عمليات Starlink»: one operation, rebuilt key by key like the snapshot.
 *
 * The page supplies what it read and what happened; the worker keeps exactly
 * the contract's keys, each bounded, and adds the extension version itself.
 * Nothing that says WHO did it or WHICH LEVANT account it was is ever sent —
 * the server takes the person from the token and derives the account.
 */
const OPS_EVENT_OPERATIONS = new Set([
  'billing_contact_create',
  'billing_contact_keep',
  'billing_contact_access',
  'billing_contact_replace',
  'data_sharing_change',
  'service_pause',
  'service_pause_cancelled',
  'service_reactivate',
  'service_plan_change',
  'subscription_update',
  'data_block_change',
]);
const OPS_EVENT_SOURCES = new Set(['extension_action', 'starlink_ui']);
const OPS_EVENT_RESULTS = new Set(['success', 'failure', 'verification_unknown']);
const OPS_EVENT_VERIFICATIONS = new Set(['verified', 'failed', 'not_read']);
const OPS_EVENT_PATHS = new Set(['ended_line', 'standby']);
const OPS_EVENT_CHANGE_PATHS = new Set(['recurring_data', 'bulk_reserved']);
const OPS_EVENT_TIMESTAMP = /^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}(:\d{2}(\.\d{1,7})?)?(Z|[+-]\d{2}:\d{2})$/;
// The operation's own time, as `Date.prototype.toISOString()` writes it — the
// strict shape the server accepts (seconds and a zone required).
const OPS_EVENT_INSTANT = /^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(\.\d{1,6})?(Z|[+-]\d{2}:\d{2})$/;
const OPS_EVENT_PRODUCT = /^[a-z0-9][a-z0-9-]{0,127}$/;
const OPS_EVENT_CODE = /^[A-Za-z0-9_:.-]{1,64}$/;
const OPS_EVENT_DISPLAY = /^[^\u0000-\u001F\u007F<>]{1,120}$/;

/** At most eight `{product_id, count}` blocks, each a product id and 0–40 — or null, never part of a target. */
function opsEventDataBlocks(raw) {
  if (!Array.isArray(raw) || raw.length === 0 || raw.length > 8) return null;
  const blocks = [];
  for (const b of raw) {
    const o = opsObject(b);
    if (!o || typeof o.product_id !== 'string' || !OPS_EVENT_PRODUCT.test(o.product_id)
      || !Number.isInteger(o.count) || o.count < 0 || o.count > 40) return null;
    blocks.push({ product_id: o.product_id, count: o.count });
  }
  return blocks;
}

function opsEventBody(event) {
  const e = opsObject(event);
  if (!e || typeof e.eventId !== 'string' || !OPS_SYNC_UUID.test(e.eventId)) return null;
  if (!OPS_EVENT_OPERATIONS.has(e.operation) || !OPS_EVENT_SOURCES.has(e.source) || !OPS_EVENT_RESULTS.has(e.result)) return null;

  const device = opsIdentityBody(e.device);
  delete device.account_reference_id;

  const details = {};
  const d = opsObject(e.details) || {};
  if (Number.isInteger(d.http_status) && d.http_status >= 100 && d.http_status <= 599) details.http_status = d.http_status;
  if (typeof d.schedule === 'boolean') details.schedule = d.schedule;
  if (typeof d.is_immediate === 'boolean') details.is_immediate = d.is_immediate;
  if (Array.isArray(d.provider_error_codes)) {
    const codes = d.provider_error_codes.filter((c) => typeof c === 'string' && OPS_EVENT_CODE.test(c)).slice(0, 5);
    if (codes.length) details.provider_error_codes = codes;
  }
  if (OPS_EVENT_VERIFICATIONS.has(d.verification)) details.verification = d.verification;
  if (typeof d.effective_at === 'string' && OPS_EVENT_TIMESTAMP.test(d.effective_at)) details.effective_at = d.effective_at;
  if (OPS_EVENT_PATHS.has(d.reactivation_path)) details.reactivation_path = d.reactivation_path;
  // A data-block change: its path, whether it applied to this cycle, and the
  // target blocks — rebuilt as product ids and counts, all or nothing.
  if (OPS_EVENT_CHANGE_PATHS.has(d.change_path)) details.change_path = d.change_path;
  if (typeof d.apply_to_current_month === 'boolean') details.apply_to_current_month = d.apply_to_current_month;
  for (const key of ['replacement_create_accepted', 'replacement_delete_accepted', 'replacement_readback_verified', 'replacement_recovered']) {
    if (typeof d[key] === 'boolean') details[key] = d[key];
  }
  const blocks = opsEventDataBlocks(d.data_blocks);
  if (blocks) details.data_blocks = blocks;

  const display = (v) => (typeof v === 'string' && OPS_EVENT_DISPLAY.test(v) ? v : null);

  return {
    event_id: e.eventId,
    // Chosen once by the page with the id; part of the event's identity.
    client_occurred_at: typeof e.occurredAt === 'string' && OPS_EVENT_INSTANT.test(e.occurredAt) ? e.occurredAt : null,
    correlation_id: typeof e.correlationId === 'string' && OPS_SYNC_UUID.test(e.correlationId) ? e.correlationId : null,
    operation: e.operation,
    source: e.source,
    result: e.result,
    extension_version: chrome.runtime.getManifest().version,
    alias_evidence: opsAliasEvidence(e.aliasEvidence) || [],
    device: Object.keys(device).length ? device : null,
    service_line_id: typeof e.serviceLineId === 'string' && OPS_IDENTIFIER.test(e.serviceLineId) ? e.serviceLineId : null,
    provider_account_reference: typeof e.accountReference === 'string' && OPS_IDENTIFIER.test(e.accountReference) ? e.accountReference : null,
    product_id: typeof e.productId === 'string' && OPS_EVENT_PRODUCT.test(e.productId) ? e.productId : null,
    previous_value: display(e.previousValue),
    new_value: display(e.newValue),
    error_code: typeof e.errorCode === 'string' && OPS_EVENT_CODE.test(e.errorCode) ? e.errorCode : null,
    details: Object.keys(details).length ? details : null,
  };
}

/*
 * One event, through the outbox: kept before the first attempt, delivered now
 * if LEVANT answers, and otherwise later under the same id with the same
 * body. `queued: true` is a success for the page — the event is durable — and
 * it tells the page the sync that would follow cannot run yet.
 */
async function handleOpsReportEvent({ event }) {
  const body = opsEventBody(event);
  if (!body) {
    return { ok: false, error: 'bad_request', retryable: false, message: EXT_STRINGS.ops_generic_failure };
  }

  const sent = await operationEvents.submit(body);
  if (sent.outcome === 'delivered') return { ok: true, recorded: sent.recorded, queued: false };
  if (sent.outcome === 'queued') return { ok: true, recorded: false, queued: true };
  return { ok: false, error: sent.code || 'bad_request', retryable: false, message: opsMessageFor(sent.code) };
}

/*
 * What an answer from the events endpoint means for the outbox. Only a
 * missing answer, 5xx, 408 and 429 are worth another try; a pairing that
 * cannot be used now waits for one that can (or ends, and takes its events
 * with it); every other refusal is an answer about THIS body, which will not
 * change.
 */
async function deliverOperationEvent(body, pairing) {
  // Sent only as the person whose event it is: the token comes from the same
  // read as a marker equal to the one the event was stored under. Paired
  // again before that read, nothing is sent and the outbox drops the event;
  // paired again after it, the request still carries the token read with it.
  const settings = await settingsForPairing(pairing);
  if (!settings) return { kind: 'pairing_ended' };

  // This ATTEMPT's clock reading, added to the stored body and never stored
  // with it: LEVANT measures this browser's clock against its own with it,
  // and it is outside the event's fingerprint, so a retry is still a replay.
  const attempt = { ...body, client_sent_at: new Date(Date.now()).toISOString() };
  const res = await opsRequest('POST', '/api/starlink/operations/events', attempt, settings);
  if (res.ok) return { kind: 'delivered', recorded: res.data.recorded === true };
  if (res.error === 'network' || res.status >= 500 || res.status === 408 || res.status === 429) {
    return { kind: 'retry', code: res.error };
  }
  if (res.error === 'not_paired' || res.error === 'reconnect_required' || res.status === 401) {
    return { kind: 'hold', code: res.error };
  }
  return { kind: 'permanent', code: res.error };
}

/*
 * The ONE owner of every write of the token and the pairing marker.
 *
 * chrome.storage.local has no compare-and-swap. endPairing(expected) used to
 * read the marker, find it still A's, and remove the token in a later call —
 * so a pairing B written in between had ITS token removed by A's expiry. Now
 * a new token (pairing code or legacy key), Unpair, an expired token's end
 * and the first marker's creation all run through this chain, one after
 * another, and each makes its check and its writes inside it: a new pairing
 * lands either before a check or after the writes, never between. options.js
 * no longer writes either key; it asks by message (PAIRING_HANDLERS). Reads
 * need no chain: a token and its marker are written in one call.
 */
let pairingChain = Promise.resolve();
function pairingMutation(fn) {
  const run = pairingChain.then(fn, fn);
  pairingChain = run.catch(() => {});
  return run;
}

/** A new pairing: the token and a fresh marker, in one write. */
function pairToken(token) {
  return pairingMutation(() => chrome.storage.local.set({ [LOCAL_KEY_TOKEN]: token, [LOCAL_KEY_PAIRING]: crypto.randomUUID() }));
}

/**
 * The current pairing's marker. Created, for an install that predates it,
 * inside the mutation chain and re-checked there, so it can never overwrite
 * the marker a pairing has just written with its token.
 */
async function pairingMarker() {
  const bag = await chrome.storage.local.get(LOCAL_KEY_PAIRING);
  if (typeof bag[LOCAL_KEY_PAIRING] === 'string') return bag[LOCAL_KEY_PAIRING];
  return pairingMutation(async () => {
    const again = await chrome.storage.local.get(LOCAL_KEY_PAIRING);
    if (typeof again[LOCAL_KEY_PAIRING] === 'string') return again[LOCAL_KEY_PAIRING];
    const marker = crypto.randomUUID();
    await chrome.storage.local.set({ [LOCAL_KEY_PAIRING]: marker });
    return marker;
  });
}

/**
 * LEVANT's address and the token of ONE pairing, read in the SAME storage call
 * as the current marker — or null when the browser is paired as somebody else
 * now. pairToken() writes a token and its marker in one call, so one read sees
 * them together: there is no second token lookup between this check and a
 * request, for a re-pair to slip into. Every request that belongs to a
 * pairing (an event, an automatic sync) is sent with what this returns.
 */
async function settingsForPairing(pairing) {
  if (typeof pairing !== 'string') return null;
  const bag = await chrome.storage.local.get([LOCAL_KEY_API_BASE, LOCAL_KEY_TOKEN, LOCAL_KEY_PAIRING]);
  if (bag[LOCAL_KEY_PAIRING] !== pairing) return null;
  return { apiBaseUrl: (bag[LOCAL_KEY_API_BASE] || '').replace(/\/+$/, ''), apiToken: bag[LOCAL_KEY_TOKEN] || '', pairing };
}

/**
 * The token is gone: so is the pairing, and every event still waiting under it.
 * Unpair, and an expired token.
 *
 * `expected` is the pairing whose token LEVANT refused, when the request was
 * sent with a token read earlier (settingsForPairing). By the time that answer
 * arrives the browser may be paired again, and the refusal is about the OLD
 * token: ending the pairing then would unpair the next person and drop their
 * own waiting events. Only the pairing that was refused is ended — checked and
 * ended inside the mutation chain, so no pairing can land in between.
 *
 * The token goes first, then the marker: no read ever sees a new marker with
 * an old token.
 */
function endPairing(expected = null) {
  return pairingMutation(async () => {
    if (expected !== null) {
      const bag = await chrome.storage.local.get(LOCAL_KEY_PAIRING);
      if (bag[LOCAL_KEY_PAIRING] !== expected) return;
    }
    await chrome.storage.local.remove(LOCAL_KEY_TOKEN);
    await chrome.storage.local.set({ [LOCAL_KEY_PAIRING]: crypto.randomUUID() });
  });
}

const operationEvents = createEventOutbox({
  storage: {
    get: (key) => chrome.storage.local.get(key),
    set: (items) => chrome.storage.local.set(items),
  },
  deliver: deliverOperationEvent,
  now: () => Date.now(),
  pairing: pairingMarker,
  // The operation name or a code — never a body.
  warn: (message, detail) => console.warn('[Ops] event outbox:', message, detail || ''),
});

// The worker is starting: an idle moment to deliver what an earlier one left.
void operationEvents.flush();

/*
 * The automatic LEVANT sync after an operation: the queue lives HERE, and only
 * here, because this worker is the one instance every Starlink tab shares. A
 * tab asks it to keep a sync, to hand over one that is due, and says how the
 * attempt went; each of those runs through the queue's single chain, so two
 * tabs can neither lose each other's lines nor both take one line's attempt.
 * The worker never runs a sync itself — that needs a Starlink page's session
 * for the fresh read — so nothing here polls. See auto-sync-queue.js and
 * ops/post-operation-sync.js.
 */
const autoSyncQueue = createAutoSyncQueue({
  storage: {
    get: (key) => chrome.storage.local.get(key),
    set: (items) => chrome.storage.local.set(items),
  },
  now: () => Date.now(),
  token: () => crypto.randomUUID(),
  // The event outbox's own pairing identity: a sync belongs to the person
  // whose operation it follows, exactly as that operation's event does.
  pairing: pairingMarker,
});

// A new pairing — a pair, a legacy key, Unpair, an expired token's
// endPairing() — makes the last person's kept syncs harmless at once. Every
// queue operation drops them anyway; this is the prompt half, not the guard.
chrome.storage.onChanged.addListener((changes, area) => {
  if (area === 'local' && changes && Object.prototype.hasOwnProperty.call(changes, LOCAL_KEY_PAIRING)) void autoSyncQueue.purge();
});

const OPS_AUTO_SYNC_VERDICTS = new Set(['done', 'retry', 'drop']);

/** Every key a tab may send, rebuilt; the queue validates the values again. */
async function handleOpsAutoSync({ action, request, serviceLineId, token, verdict }) {
  const line = typeof serviceLineId === 'string' && OPS_IDENTIFIER.test(serviceLineId) ? serviceLineId : null;
  let answer;
  if (action === 'enqueue') {
    const r = opsObject(request) || {};
    answer = await autoSyncQueue.enqueue({
      serviceLineId: typeof r.serviceLineId === 'string' ? r.serviceLineId : null,
      operation: OPS_EVENT_OPERATIONS.has(r.operation) ? r.operation : null,
      correlationId: typeof r.correlationId === 'string' ? r.correlationId : null,
      syncNow: r.syncNow !== false,
      effect: opsObject(r.effect),
    });
  } else if (action === 'claim') {
    answer = await autoSyncQueue.claim({ serviceLineId: line });
  } else if (action === 'report') {
    if (!line || typeof token !== 'string' || !OPS_SYNC_UUID.test(token) || !OPS_AUTO_SYNC_VERDICTS.has(verdict)) {
      return { ok: false, error: 'bad_request' };
    }
    answer = await autoSyncQueue.report({ serviceLineId: line, token, verdict });
  } else if (action === 'settle') {
    if (!line) return { ok: false, error: 'bad_request' };
    answer = await autoSyncQueue.settle({ serviceLineId: line });
  } else if (action === 'nextDue') {
    answer = { nextDue: await autoSyncQueue.nextDue() };
  } else {
    return { ok: false, error: 'bad_request' };
  }
  return { ok: true, answer };
}
