/**
 * Options page.
 *
 *   chrome.storage.local.apiBaseUrl  — backend base URL
 *   chrome.storage.local.apiToken    — bearer token, minted by pairing
 *
 * This page READS the token (to show whether the browser is paired) and never
 * writes it, or its pairing marker (`opsPairingEpoch`): a new token and
 * Unpair are messages to the worker (`pairingSetToken`, `pairingClear`), the
 * one owner of both keys. A token change here used to be a direct write, and
 * an expired token's end in the worker could interleave with it and remove
 * the token just saved — the worker now makes every such change one at a
 * time (background.js, pairingMutation).
 *
 * Pairing is the ONE way a token is provisioned: the user generates a short
 * code on the dashboard and pastes it here. We POST to
 * /api/platform/pairing/exchange and hand the minted token to the worker. The
 * plaintext code never lives on disk. A field for pasting a token by hand
 * stayed here after the command that issued those tokens was retired; it
 * named a command that no longer exists and is gone (0.10.9). A token already
 * stored keeps working, or is refused as `token_legacy` and re-paired, as
 * before.
 *
 * UI strings here are Arabic — the popup, options, and content scripts
 * all run as one Arabic surface for the employees who use them.
 */

const KEY_BASE = 'apiBaseUrl';
const KEY_TOKEN = 'apiToken';
// Sign-in accessibility assist — off unless this is explicitly true. Read by
// the content script ops/sign-in-assist.js, which follows live changes.
const KEY_ASSIST = 'signInAssistEnabled';

/** Ask the worker to change the pairing. True only when it says it did. */
async function askWorker(message) {
    try {
        const res = await chrome.runtime.sendMessage(message);
        return !!(res && res.ok === true);
    } catch {
        return false;
    }
}

const el = (id) => document.getElementById(id);
let savedBase = '';

/**
 * A short, human-readable device name (e.g. "Chrome على Windows") used only
 * when the user didn't type a name on the dashboard. We deliberately avoid
 * sending the raw User-Agent — it's noisy and unreadable in the devices list.
 */
function friendlyDeviceName() {
    const ua = navigator.userAgent || '';
    const browser =
        /Edg\//.test(ua) ? 'Edge' :
        /OPR\/|Opera/.test(ua) ? 'Opera' :
        /Firefox\//.test(ua) ? 'Firefox' :
        /Chrome\//.test(ua) ? 'Chrome' :
        /Safari\//.test(ua) ? 'Safari' : EXT_STRINGS.device_browser_fallback;
    const os =
        /Windows/.test(ua) ? 'Windows' :
        /Android/.test(ua) ? 'Android' :
        /(iPhone|iPad|iPod)/.test(ua) ? 'iOS' :
        /Mac OS X|Macintosh/.test(ua) ? 'macOS' :
        /Linux/.test(ua) ? 'Linux' : EXT_STRINGS.device_os_fallback;
    return EXT_STRINGS.device_on(browser, os).slice(0, 60);
}

async function init() {
    const data = await chrome.storage.local.get([KEY_BASE, KEY_TOKEN]);
    savedBase = data[KEY_BASE] || '';
    el('api-base').value = savedBase;
    refreshPairedState(!!data[KEY_TOKEN]);

    el('api-base').addEventListener('change', () => {
        const v = el('api-base').value.trim();
        if (v) el('dashboard-url').textContent = v;
    });
    if (savedBase) el('dashboard-url').textContent = savedBase;

    el('pair').addEventListener('click', onPair);
    el('unpair').addEventListener('click', onUnpair);

    el('origin').textContent = location.origin;

    await initAssist();
}

/** The sign-in accessibility assist toggle. Default off; persisted locally. */
async function initAssist() {
    el('assist-title').textContent = EXT_STRINGS.opt_assist_title;
    el('assist-intro').textContent = EXT_STRINGS.opt_assist_intro;
    el('assist-enabled-label').textContent = EXT_STRINGS.opt_assist_enabled_label;

    const data = await chrome.storage.local.get(KEY_ASSIST);
    const checkbox = el('assist-enabled');
    const setAssistStatus = (on) => {
        el('assist-status').textContent = on ? EXT_STRINGS.opt_assist_on : EXT_STRINGS.opt_assist_off;
    };
    checkbox.checked = data[KEY_ASSIST] === true;
    setAssistStatus(checkbox.checked);

    checkbox.addEventListener('change', async () => {
        const on = checkbox.checked === true;
        await chrome.storage.local.set({ [KEY_ASSIST]: on });
        setAssistStatus(on);
    });
}

function refreshPairedState(paired) {
    el('paired-status').textContent = paired ? EXT_STRINGS.opt_paired : EXT_STRINGS.opt_not_paired;
    el('pair-block').hidden    = paired;
    el('paired-block').hidden  = !paired;
}

function setStatus(text, kind) {
    const node = el('status');
    node.textContent = text;
    node.className = 'status' + (kind ? ' ' + kind : '');
}

async function ensureBaseAndPermission() {
    const raw = (el('api-base').value || '').trim();
    let base;
    try { base = new URL(raw); } catch {
        setStatus(EXT_STRINGS.opt_invalid_base_url, 'error');
        return null;
    }
    const isLocal = base.hostname === 'localhost' || base.hostname === '127.0.0.1';
    if (base.protocol !== 'https:' && !(base.protocol === 'http:' && isLocal)) {
        setStatus(EXT_STRINGS.opt_https_required, 'error');
        return null;
    }
    const origin = `${base.protocol}//${base.host}/*`;
    let granted = false;
    try { granted = await chrome.permissions.request({ origins: [origin] }); } catch { /* ignore */ }
    if (!granted) {
        setStatus(EXT_STRINGS.opt_permission_denied, 'error');
        return null;
    }
    await chrome.storage.local.set({ [KEY_BASE]: base.origin });
    savedBase = base.origin;
    el('dashboard-url').textContent = base.origin;
    return base.origin;
}

async function onPair() {
    setStatus(EXT_STRINGS.opt_pairing);
    const base = await ensureBaseAndPermission();
    if (!base) return;

    const code = (el('pair-code').value || '').trim();
    if (!/^[A-Za-z0-9-]{8,12}$/.test(code)) {
        setStatus(EXT_STRINGS.opt_bad_code_format, 'error');
        return;
    }

    let resp;
    try {
        resp = await fetch(base + '/api/platform/pairing/exchange', {
            method: 'POST',
            mode: 'cors',
            cache: 'no-store',
            credentials: 'omit',
            headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
            body: JSON.stringify({ code, name: friendlyDeviceName() }),
        });
    } catch {
        setStatus(EXT_STRINGS.opt_backend_unreachable, 'error');
        return;
    }

    if (resp.status === 422) {
        setStatus(EXT_STRINGS.opt_code_invalid_or_expired, 'error');
        el('pair-code').value = '';
        return;
    }
    if (resp.status === 429) {
        setStatus(EXT_STRINGS.opt_too_many_attempts, 'error');
        return;
    }
    if (!resp.ok) {
        setStatus(EXT_STRINGS.opt_pairing_failed, 'error');
        return;
    }

    const json = await resp.json().catch(() => null);
    const token = json?.token;
    if (typeof token !== 'string' || token.length < 20) {
        setStatus(EXT_STRINGS.opt_unexpected_response, 'error');
        return;
    }

    if (!(await askWorker({ type: 'pairingSetToken', token }))) {
        setStatus(EXT_STRINGS.opt_pairing_failed, 'error');
        return;
    }
    el('pair-code').value = '';
    refreshPairedState(true);
    setStatus(EXT_STRINGS.opt_pair_success, 'ok');
}

async function onUnpair() {
    if (!(await askWorker({ type: 'pairingClear' }))) {
        setStatus(EXT_STRINGS.opt_unpair_failed, 'error');
        return;
    }
    refreshPairedState(false);
    setStatus(EXT_STRINGS.opt_key_removed, 'warn');
}

init();
