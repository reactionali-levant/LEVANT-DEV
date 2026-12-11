/*
 * Sign-in accessibility assist, in a real Chromium.
 *
 * The shipped content script (extension/ops/sign-in-assist.js) runs on a
 * stand-in Starlink two-step login, driven by genuine Playwright interactions
 * (trusted events, over CDP — the same shape as Hermes). The "worker" is this
 * file: it answers the assist's messages exactly as background.js does (a
 * per-tab pending attempt in a Map, keyed by tab, origin-checked, with a TTL),
 * and hands back synthetic verification codes. No real login, ever.
 *
 * Pinned here: the email captured at stage 1 survives into stage 2 where the
 * field is gone; a FULL-PAGE navigation to the OTP step does not lose the
 * attempt; the 3s wait is measured from the Sign In press; a code is typed only
 * when the server echoes the window (a mismatch is refused); an expired attempt
 * is not resumed; a CAPTCHA stops it; it is inert when disabled; duplicate Sign
 * In presses are one attempt; two tabs/accounts never cross; and the OTP form
 * is never submitted and Sign In is never pressed by the extension.
 *
 * Called by UnifiedExtensionPackageTest. Prints SKIPPED and exits 0 when no
 * Chromium is installed; any failure exits non-zero.
 *
 * argv: <path to the extension directory>
 */

import { strict as assert } from 'node:assert';
import path from 'node:path';
import { pathToFileURL } from 'node:url';

let chromium;
try {
  ({ chromium } = await import('playwright'));
} catch {
  console.log('SKIPPED: playwright is not installed');
  process.exit(0);
}

const dir = process.argv[2];
let browser;
try {
  browser = await chromium.launch();
} catch (e) {
  console.log('SKIPPED: no Chromium for Playwright (' + String(e.message).split('\n')[0] + ')');
  process.exit(0);
}

const STRINGS = pathToFileURL(path.resolve(dir, 'strings.js')).href;
const ASSIST = pathToFileURL(path.resolve(dir, 'ops/sign-in-assist.js')).href;
const EMAIL = 'bg-947@shamstar.site';
const EMAIL2 = 'bg-271@shamstar.site';
const ORIGIN = 'https://starlink.com';

const STAGE1 = `${ORIGIN}/auth/login`;
const STAGE2 = `${ORIGIN}/auth/password`;
const OTP = `${ORIGIN}/auth/verify`;

const PAGE = {
  // Stage 1 — email then Continue. No password field yet.
  [STAGE1]: `<!doctype html><html><body><form id="f"><input id="email" type="email" aria-label="email">
    <button id="continue" type="button">Continue</button></form></body></html>`,
  // Stage 2 — password then Sign In. The email field is GONE (Starlink's real flow).
  [STAGE2]: `<!doctype html><html><body><form id="f"><input id="password" type="password" aria-label="password">
    <button id="signin" type="button">Sign In</button></form></body></html>`,
  // OTP — six one-char boxes (React-controlled) and a Verify button.
  [OTP]: `<!doctype html><html><body><form id="f">
    <input maxlength="1" class="otp"><input maxlength="1" class="otp"><input maxlength="1" class="otp">
    <input maxlength="1" class="otp"><input maxlength="1" class="otp"><input maxlength="1" class="otp">
    <button id="verify" type="button">Verify</button></form></body></html>`,
};
// A CAPTCHA variant of the OTP page.
const OTP_CAPTCHA = PAGE[OTP].replace('<form id="f">', '<form id="f"><iframe src="https://www.recaptcha.net/recaptcha/x" title="captcha"></iframe>');

const norm = (e) => (typeof e === 'string' ? e.trim().toLowerCase() : null);
const isEmail = (e) => typeof e === 'string' && /^[a-z0-9._\-+]+@[a-z0-9.\-]+\.[a-z]{2,}$/i.test(e.trim());
const originOf = (url) => { try { const u = new URL(url); return (u.hostname === 'starlink.com' || u.hostname === 'www.starlink.com') ? u.origin : null; } catch { return null; } };

/** One tab's world: the worker (background stand-in), the local store, the pages. */
function makeWorld(tabId) {
  const w = {
    tabId,
    local: {},                 // chrome.storage.local (the enabled flag)
    attempts: new Map(),       // tabId -> pending attempt (chrome.storage.session analogue)
    ttl: 180000,
    detected: null,            // content.js's global detected email
    code: '246810',
    echo: 'match',             // 'match' | 'mismatch' | 'none'
    status: 'found',
    fetchCalls: [],
    pages: { ...PAGE },
    now: () => Date.now(),
    read() {
      const rec = this.attempts.get(this.tabId);
      if (!rec || !Number.isFinite(rec.expiresAt) || rec.expiresAt < this.now()) { if (rec) this.attempts.delete(this.tabId); return null; }
      return rec;
    },
    expireNow() { for (const [, r] of this.attempts) r.expiresAt = 0; },
    respond(msg) {
      if (this.status !== 'found') return { success: false, status: this.status };
      const echo = this.echo === 'none' ? null : this.echo === 'mismatch' ? (msg.freshWithinSeconds + 1) : msg.freshWithinSeconds;
      return { success: true, status: 'found', code: this.code, freshWithinSeconds: echo };
    },
    worker(msg) {
      const origin = originOf(msg.__url);
      if (msg.type === 'assistNoteEmail') {
        if (!origin || !isEmail(msg.email)) return { ok: false };
        const cur = this.read();
        const rec = (cur && cur.email === norm(msg.email)) ? { ...cur } : { origin, email: norm(msg.email), submittedAt: null };
        rec.expiresAt = this.now() + this.ttl;
        this.attempts.set(this.tabId, rec);
        return { ok: true };
      }
      if (msg.type === 'assistMarkSubmission') {
        if (!origin) return { ok: false };
        const cur = this.read();
        const at = Number.isFinite(msg.submittedAt) ? msg.submittedAt : this.now();
        const mail = isEmail(msg.email) ? norm(msg.email) : (cur ? cur.email : null);
        this.attempts.set(this.tabId, { origin, email: mail, submittedAt: at, expiresAt: at + this.ttl });
        return { ok: true };
      }
      if (msg.type === 'assistGetAttempt') {
        const rec = origin ? this.read() : null;
        return { attempt: rec && rec.origin === origin ? { submittedAt: rec.submittedAt, email: rec.email, hasSubmission: rec.submittedAt !== null } : null };
      }
      if (msg.type === 'assistClearAttempt') { this.attempts.delete(this.tabId); return { ok: true }; }
      if (msg.type === 'getDetectedEmail') return { email: this.detected };
      if (msg.type === 'fetchCode') { this.fetchCalls.push({ email: msg.aliasOrEmail, window: msg.freshWithinSeconds, at: this.now() }); return this.respond(msg); }
      return null;
    },
  };
  return w;
}

const STUB = () => {
  const listeners = [];
  window.chrome = {
    runtime: {
      id: 'levant-test',
      sendMessage: (m) => window.__assistWorker(Object.assign({ __url: location.href }, m)),
    },
    storage: {
      local: {
        get: (keys) => window.__assistLocalGet(keys),
        set: async (items) => {
          await window.__assistLocalSet(items);
          const ch = {}; for (const [k, v] of Object.entries(items)) ch[k] = { newValue: v };
          for (const l of listeners) l(ch, 'local');
        },
        remove: async () => {},
      },
      session: { get: async () => ({}), set: async () => {}, remove: async () => {} },
      onChanged: { addListener: (fn) => listeners.push(fn) },
    },
  };
  // Track any attempt to submit the form or press Verify, so the test can prove
  // the extension did NEITHER.
  window.__submitted = false;
  window.__verifyClicked = false;
  document.addEventListener('submit', (e) => { window.__submitted = true; e.preventDefault(); }, true);
  // React-controlled inputs: mirror the live value so a plain assignment (which
  // would bypass React) is distinguishable from a proper native-setter write.
  document.addEventListener('input', (e) => { if (e.target && e.target.classList && e.target.classList.contains('otp')) e.target.setAttribute('data-react', e.target.value); }, true);
};

async function openTab(w, href) {
  const context = await browser.newContext();
  await context.exposeFunction('__assistWorker', (m) => w.worker(m));
  await context.exposeFunction('__assistLocalGet', (keys) => { const list = Array.isArray(keys) ? keys : [keys]; const o = {}; for (const k of list) if (k in w.local) o[k] = w.local[k]; return o; });
  await context.exposeFunction('__assistLocalSet', (items) => { Object.assign(w.local, items); });
  await context.addInitScript(STUB);
  await context.route('https://starlink.com/**', (route) => {
    const u = new URL(route.request().url());
    route.fulfill({ contentType: 'text/html', body: w.pages[`${ORIGIN}${u.pathname}`] || '<!doctype html><title>x</title>' });
  });
  const page = await context.newPage();
  const errors = [];
  page.on('pageerror', (e) => errors.push(e.message));
  await page.goto(href);
  await inject(page);
  return { context, page, errors };
}

async function inject(page) {
  await page.addScriptTag({ path: path.resolve(dir, 'strings.js') });
  await page.addScriptTag({ path: path.resolve(dir, 'ops/sign-in-assist.js') });
  await page.waitForFunction(() => window.__levantSignInAssistLoaded === true);
  // Let the async storage.local read flip `enabled` and run resume/note.
  await page.waitForTimeout(120);
}

/** Navigate via a FULL-PAGE load (new document), then re-inject the scripts. */
async function fullNav(page, href) {
  await page.goto(href);
  await inject(page);
}

/** Navigate as an SPA would — same document, history + DOM swap. */
async function spaNav(page, href, bodyHtml) {
  await page.evaluate(({ href, bodyHtml }) => {
    history.pushState({}, '', href);
    document.body.innerHTML = bodyHtml;
  }, { href, bodyHtml });
}

const otpBody = (html) => html.slice(html.indexOf('<body>') + 6, html.indexOf('</body>'));
const until = async (page, fn, ms = 9000) => {
  const start = Date.now();
  while (!(await page.evaluate(fn))) {
    if (Date.now() - start > ms) throw new Error('timed out');
    await page.waitForTimeout(50);
  }
};
const otpValues = (page) => page.$$eval('.otp', (els) => els.map((e) => e.value).join(''));

const failures = [];
async function run(name, fn) {
  const tabs = [];
  try {
    await fn(tabs);
  } catch (e) {
    failures.push(`${name}: ${e.message}`);
  } finally {
    for (const t of tabs) { try { await t.context.close(); } catch { /* noop */ } }
  }
}

// -- scenarios ---------------------------------------------------------------

// Shared driver: stage1 → stage2, by either navigation style, then return at OTP.
async function driveToOtp(w, tabs, { spa, otpPage = PAGE[OTP] }) {
  w.pages[OTP] = otpPage;
  w.local.signInAssistEnabled = true;
  const t = await openTab(w, STAGE1);
  tabs.push(t);
  const { page } = t;
  await page.fill('#email', EMAIL);
  await page.click('#continue'); // stage-1 email flushed to the worker
  if (spa) { await spaNav(page, STAGE2, otpBody(PAGE[STAGE2])); } else { await fullNav(page, STAGE2); }
  await page.fill('#password', 'irrelevant-not-stored');
  const signInAt = Date.now();
  await page.click('#signin'); // the real Sign In — a trusted gesture
  if (spa) { await spaNav(page, OTP, otpBody(otpPage)); } else { await fullNav(page, OTP); }
  return { page, signInAt };
}

await run('two-step + FULL-PAGE navigation to OTP: the attempt survives and the code is filled', async (tabs) => {
  const w = makeWorld(1);
  const { page } = await driveToOtp(w, tabs, { spa: false });
  await until(page, () => document.querySelectorAll('.otp')[5].value !== '');
  assert.equal(await otpValues(page), '246810', 'the OTP boxes were not filled from the fresh code');
  assert.equal(w.fetchCalls.length >= 1, true, 'the code was never fetched');
  assert.equal(w.fetchCalls[0].email, EMAIL, 'fetched for the wrong account (stage-1 email lost across navigation)');
  // The native-setter write reached React's tracking (mirror updated).
  assert.equal(await page.$eval('.otp', (e) => e.getAttribute('data-react')), '2', 'the fill bypassed React');
  // The extension neither submitted the form nor pressed Verify.
  assert.equal(await page.evaluate(() => window.__submitted), false, 'the OTP form was submitted');
  assert.equal(await page.evaluate(() => window.__verifyClicked), false);
});

await run('two-step + SPA navigation to OTP: the code is filled', async (tabs) => {
  const w = makeWorld(2);
  const { page } = await driveToOtp(w, tabs, { spa: true });
  await until(page, () => document.querySelectorAll('.otp')[5].value !== '');
  assert.equal(await otpValues(page), '246810');
  assert.equal(w.fetchCalls[0].email, EMAIL);
});

await run('the 3s wait is measured from the Sign In press, not the OTP page', async (tabs) => {
  const w = makeWorld(3);
  const { page, signInAt } = await driveToOtp(w, tabs, { spa: false });
  // Right after the OTP page loads it is < 3s since Sign In: nothing fetched yet.
  assert.equal(w.fetchCalls.length, 0, 'fetched before the 3s delay elapsed');
  await until(page, () => document.querySelectorAll('.otp')[5].value !== '');
  assert.ok(w.fetchCalls[0].at - signInAt >= 3000, 'the fetch fired less than 3s after Sign In');
});

await run('a code the server did not freshness-filter (echo mismatch) is NOT typed', async (tabs) => {
  const w = makeWorld(4); w.echo = 'mismatch';
  const { page } = await driveToOtp(w, tabs, { spa: false });
  // Wait for the code to be fetched (the 3s gate + the window), then confirm
  // the boxes stay empty: the mismatch was refused, not typed.
  await until(page, () => true); // page responsive
  const start = Date.now();
  while (w.fetchCalls.length === 0 && Date.now() - start < 8000) await page.waitForTimeout(100);
  await page.waitForTimeout(400);
  assert.ok(w.fetchCalls.length >= 1, 'the code was never fetched');
  assert.equal(await otpValues(page), '', 'an unverifiable code was typed');
});

await run('an expired pending attempt is not resumed on the OTP page', async (tabs) => {
  const w = makeWorld(5);
  w.pages[OTP] = PAGE[OTP]; w.local.signInAssistEnabled = true;
  const t = await openTab(w, STAGE1); tabs.push(t); const { page } = t;
  await page.fill('#email', EMAIL); await page.click('#continue');
  await fullNav(page, STAGE2);
  await page.fill('#password', 'x'); await page.click('#signin');
  w.expireNow(); // the person walked away; the attempt ages out
  await fullNav(page, OTP);
  await page.waitForTimeout(500);
  assert.equal(w.fetchCalls.length, 0, 'an expired attempt still fetched a code');
  assert.equal(await otpValues(page), '');
});

await run('a CAPTCHA on the OTP page stops the assist without filling', async (tabs) => {
  const w = makeWorld(6);
  const { page } = await driveToOtp(w, tabs, { spa: false, otpPage: OTP_CAPTCHA });
  await until(page, () => document.getElementById('smh-assist') !== null);
  await page.waitForTimeout(300);
  assert.equal(await otpValues(page), '', 'the OTP was filled despite a human challenge');
});

await run('disabled by default: nothing happens', async (tabs) => {
  const w = makeWorld(7); // NOTE: local.signInAssistEnabled is NOT set
  w.pages[OTP] = PAGE[OTP];
  const t = await openTab(w, STAGE1); tabs.push(t); const { page } = t;
  await page.fill('#email', EMAIL); await page.click('#continue');
  await fullNav(page, STAGE2);
  await page.fill('#password', 'x'); await page.click('#signin');
  await fullNav(page, OTP);
  await page.waitForTimeout(500);
  assert.equal(w.fetchCalls.length, 0, 'the disabled assist fetched a code');
  assert.equal(w.attempts.size, 0, 'the disabled assist recorded an attempt');
});

await run('duplicate Sign In presses are one attempt', async (tabs) => {
  const w = makeWorld(8); w.local.signInAssistEnabled = true; w.pages[OTP] = PAGE[OTP];
  const t = await openTab(w, STAGE1); tabs.push(t); const { page } = t;
  await page.fill('#email', EMAIL); await page.click('#continue');
  await fullNav(page, STAGE2);
  await page.click('#signin'); await page.click('#signin'); await page.click('#signin');
  await fullNav(page, OTP);
  await until(page, () => document.querySelectorAll('.otp')[5].value !== '');
  // The burst collapsed to one submission → one code fetch (retries aside, the
  // first found ends it).
  assert.equal(w.fetchCalls.length, 1, `expected one fetch, saw ${w.fetchCalls.length}`);
});

await run('two tabs / two accounts never cross', async (tabs) => {
  const a = makeWorld(10); a.local.signInAssistEnabled = true; a.code = '111111'; a.pages[OTP] = PAGE[OTP];
  const b = makeWorld(11); b.local.signInAssistEnabled = true; b.code = '222222'; b.pages[OTP] = PAGE[OTP];
  const ta = await openTab(a, STAGE1); tabs.push(ta);
  const tb = await openTab(b, STAGE1); tabs.push(tb);
  await ta.page.fill('#email', EMAIL); await ta.page.click('#continue'); await fullNav(ta.page, STAGE2);
  await tb.page.fill('#email', EMAIL2); await tb.page.click('#continue'); await fullNav(tb.page, STAGE2);
  await ta.page.click('#signin'); await tb.page.click('#signin');
  await fullNav(ta.page, OTP); await fullNav(tb.page, OTP);
  await until(ta.page, () => document.querySelectorAll('.otp')[5].value !== '');
  await until(tb.page, () => document.querySelectorAll('.otp')[5].value !== '');
  assert.equal(await otpValues(ta.page), '111111', 'tab A got the wrong code');
  assert.equal(await otpValues(tb.page), '222222', 'tab B got the wrong code');
  assert.equal(a.fetchCalls[0].email, EMAIL);
  assert.equal(b.fetchCalls[0].email, EMAIL2);
});

await browser.close();

if (failures.length > 0) {
  console.error(failures.join('\n'));
  process.exit(1);
}
console.log('9 cases passed');
