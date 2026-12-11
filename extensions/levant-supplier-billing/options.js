/**
 * Pairing, and nothing else.
 *
 * The supplier signs in to LEVANT once, generates a five-minute code on their
 * dashboard and pastes it here. We exchange it for a Sanctum bearer token bound
 * to that person, and store the token in this extension's own
 * `chrome.storage.local`.
 *
 * That is what makes a sideloaded package safe to hand to an external party:
 * the credential is minted per person and revocable per person. A shared secret
 * baked into the source would not be — a folder fifty people unzipped has no
 * secrets in it, which is the lesson the ops-report bot token taught this
 * repository.
 */
(() => {
  'use strict';

  const KEY_BASE = 'levant_base_url';
  const KEY_TOKEN = 'levant_token';

  const el = (id) => document.getElementById(id);
  const setStatus = (text, kind) => {
    const node = el('status');
    node.textContent = text;
    node.className = 'status' + (kind ? ' ' + kind : '');
  };

  const load = async () => {
    const s = await chrome.storage.local.get([KEY_BASE, KEY_TOKEN]);
    if (s[KEY_BASE]) el('base-url').value = s[KEY_BASE];
    el('paired-state').textContent = s[KEY_TOKEN] ? 'الحالة: مربوط' : 'الحالة: غير مربوط';
  };

  /**
   * The backend origin, over HTTPS, with the host permission actually granted.
   *
   * `optional_host_permissions` rather than a baked-in host: the deployment's
   * address is not this package's business, and requesting the permission at
   * pairing time means the extension holds access to exactly one origin the
   * user approved.
   */
  const ensureBase = async () => {
    let base;
    try {
      base = new URL((el('base-url').value || '').trim());
    } catch {
      setStatus('عنوان غير صالح', 'error');
      return null;
    }

    const isLocal = base.hostname === 'localhost' || base.hostname === '127.0.0.1';
    if (base.protocol !== 'https:' && !(base.protocol === 'http:' && isLocal)) {
      setStatus('يجب أن يكون العنوان HTTPS', 'error');
      return null;
    }

    let granted = false;
    try {
      granted = await chrome.permissions.request({ origins: [`${base.protocol}//${base.host}/*`] });
    } catch { /* treated as refused */ }
    if (!granted) {
      setStatus('لم يتم منح الإذن للعنوان', 'error');
      return null;
    }

    await chrome.storage.local.set({ [KEY_BASE]: base.origin });
    return base.origin;
  };

  const pair = async () => {
    setStatus('جارٍ الربط…');
    const base = await ensureBase();
    if (!base) return;

    const code = (el('pair-code').value || '').trim();
    if (!/^[A-Za-z0-9-]{8,12}$/.test(code)) {
      setStatus('صيغة الرمز غير صحيحة', 'error');
      return;
    }

    let res;
    try {
      res = await fetch(base + '/api/platform/pairing/exchange', {
        method: 'POST',
        mode: 'cors',
        cache: 'no-store',
        // No cookies. The pairing code is the only credential this leg carries,
        // and sending a session alongside it would make the endpoint ambiguous
        // about which one authorised the exchange.
        credentials: 'omit',
        headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
        body: JSON.stringify({ code, name: 'Supplier billing' }),
      });
    } catch {
      setStatus('تعذّر الوصول إلى النظام', 'error');
      return;
    }

    if (res.status === 422) {
      setStatus('الرمز غير صالح أو منتهي', 'error');
      el('pair-code').value = '';
      return;
    }
    if (res.status === 429) {
      setStatus('محاولات كثيرة — انتظر قليلًا', 'error');
      return;
    }
    if (!res.ok) {
      setStatus('فشل الربط', 'error');
      return;
    }

    const json = await res.json().catch(() => null);
    const token = json && json.token;
    if (typeof token !== 'string' || token.length < 20) {
      setStatus('استجابة غير متوقعة', 'error');
      return;
    }

    await chrome.storage.local.set({ [KEY_TOKEN]: token });
    el('pair-code').value = '';
    await load();
    setStatus('تم الربط بنجاح', 'ok');
  };

  const unpair = async () => {
    await chrome.storage.local.remove(KEY_TOKEN);
    await load();
    setStatus('تم إلغاء الربط', 'ok');
  };

  el('pair').addEventListener('click', pair);
  el('unpair').addEventListener('click', unpair);
  load();
})();
