/*
 * Where the mail helper's «احصل على الرمز» button appears, in a real Chromium.
 *
 * The content script that owns it (the manifest's first entry, in its order)
 * runs on stand-in Starlink pages with `chrome.*` stubbed. Pinned:
 *
 *  - the sign-in, verification and forgot-password pages keep it, as before;
 *  - inside the account it is on Settings (and its sub-pages) and nowhere
 *    else — not Home, a service line, billing or devices;
 *  - Starlink navigates without loading pages: Settings → Home takes it away
 *    and Home → Settings brings it back, through the page's OWN pushState;
 *  - one host, ever: a host an orphaned copy of the script left behind is
 *    removed, never doubled;
 *  - inside the account the DOM is not watched: a burst of Starlink
 *    re-rendering runs none of the sign-in form checks, and on a sign-in page
 *    a burst is coalesced instead of checked once per change.
 *
 * Called by `UnifiedExtensionPackageTest`. Prints SKIPPED and exits 0 when no
 * Chromium is installed for Playwright; any failure exits non-zero.
 *
 * argv: <path to the extension directory>
 */

import { strict as assert } from 'node:assert';
import { readFileSync } from 'node:fs';
import path from 'node:path';

let chromium;
try {
  ({ chromium } = await import('playwright'));
} catch {
  console.log('SKIPPED: playwright is not installed');
  process.exit(0);
}

const dir = process.argv[2];
const manifest = JSON.parse(readFileSync(path.join(dir, 'manifest.json'), 'utf8'));
const helper = manifest.content_scripts.find((entry) => entry.js.includes('content.js'));
assert.ok(helper, 'no content script entry carries content.js');
assert.ok(helper.matches.some((m) => m.includes('/account/')) && helper.matches.some((m) => m.includes('/auth/')), 'the helper no longer runs on both areas');

let browser;
try {
  browser = await chromium.launch();
} catch (e) {
  console.log('SKIPPED: no Chromium for Playwright (' + String(e.message).split('\n')[0] + ')');
  process.exit(0);
}

const STUB = () => {
  window.chrome = {
    runtime: {
      id: 'levant-test',
      getURL: (p) => location.origin + '/__ext/' + p,
      getManifest: () => ({ version: '0.10.4' }),
      sendMessage: async () => ({ ok: true }),
    },
    storage: {
      local: { get: async () => ({}), set: async () => {} },
      session: { get: async () => ({}), set: async () => {} },
      onChanged: { addListener: () => {} },
    },
  };
  // Counts the sign-in form checks (looksLike2FA's code-input query), and
  // every look for the helper's own host — what any check of this script
  // does first, so a watcher that runs at all is counted.
  window.__formChecks = 0;
  window.__hostLookups = 0;
  const query = Document.prototype.querySelectorAll;
  Document.prototype.querySelectorAll = function (selector) {
    if (typeof selector === 'string' && selector.includes('one-time-code')) window.__formChecks++;
    return query.call(this, selector);
  };
  const byId = Document.prototype.getElementById;
  Document.prototype.getElementById = function (id) {
    if (id === 'smh-host') window.__hostLookups++;
    return byId.call(this, id);
  };
};

const PAGES = {
  '/auth/login': '<main><h1>Sign in</h1><input type="email" name="email"><input type="password" name="password"></main>',
  '/auth/verify': '<main><h1>Verify</h1><input autocomplete="one-time-code"></main>',
  '/auth/forgot-password': '<main><h1>Forgot</h1><input type="email" name="email"></main>',
};
const page = (p) => `<!doctype html><html><body>${PAGES[p] || '<main id="starlink-app"><h1>Starlink account</h1></main>'}</body></html>`;

async function open(href, { prepare } = {}) {
  const context = await browser.newContext({ viewport: { width: 1280, height: 800 } });
  const errors = [];
  await context.addInitScript(STUB);
  await context.route('https://starlink.com/**', (route) => {
    const url = new URL(route.request().url());
    if (url.pathname.startsWith('/api/')) return route.fulfill({ status: 200, contentType: 'application/json', body: '{"email":"owner@example.com"}' });
    return route.fulfill({ contentType: 'text/html', body: page(url.pathname) });
  });
  const tab = await context.newPage();
  tab.on('pageerror', (e) => errors.push(e.message));
  await tab.goto(href);
  if (prepare) await tab.evaluate(prepare);
  for (const file of helper.css || []) await tab.addStyleTag({ path: path.join(dir, file) });
  for (const file of helper.js) await tab.addScriptTag({ path: path.join(dir, file) });
  // document_idle: the script has run its first check.
  await tab.waitForTimeout(80);
  return { context, tab, errors };
}

const hosts = (tab) => tab.locator('#smh-host').count();
const until = async (condition, ms = 3000) => {
  const start = Date.now();
  while (!(await condition())) {
    if (Date.now() - start > ms) throw new Error('timed out waiting');
    await new Promise((r) => setTimeout(r, 25));
  }
};

const failures = [];
let passed = 0;
async function check(name, fn) {
  let session = null;
  try {
    await fn(async (...args) => (session = await open(...args)));
    if (session) assert.deepEqual(session.errors, [], 'the page threw');
    passed++;
    console.log(`  ok   ${name}`);
  } catch (e) {
    failures.push(name);
    console.log(`  FAIL ${name}: ${e.message}`);
  } finally {
    if (session) await session.context.close();
  }
}

await check('sign-in, verification and forgot-password keep the button, bottom corner as before', async (start) => {
  for (const p of ['/auth/login', '/auth/verify', '/auth/forgot-password']) {
    const { tab, context } = await start('https://starlink.com' + p);
    await until(async () => (await hosts(tab)) === 1);
    assert.equal(await tab.locator('#smh-host').evaluate((el) => el.classList.contains('smh-host--top')), false, p);
    assert.equal(await tab.locator('#smh-button').textContent(), (await tab.evaluate(() => globalThis.EXT_STRINGS.get_code_idle)), p);
    await context.close();
  }
});

await check('Settings and its sub-pages show it, at the top centre, without the public reset link', async (start) => {
  for (const p of ['/account/settings', '/account/settings/notifications', '/account/settings/privacy']) {
    const { tab, context } = await start('https://starlink.com' + p);
    await until(async () => (await hosts(tab)) === 1);
    assert.equal(await tab.locator('#smh-host').evaluate((el) => el.classList.contains('smh-host--top')), true, p);
    assert.equal(await tab.locator('#smh-reset-button').isVisible(), false, p);
    await context.close();
  }
});

await check('Home, a service line, billing, devices and every other account page: no button', async (start) => {
  for (const p of ['/account/home', '/account/service-line/SL-DF-9566406-91967-76', '/account/billing', '/account/devices', '/account/subscriptions', '/account/settingsx']) {
    const { tab, context } = await start('https://starlink.com' + p);
    await tab.waitForTimeout(300);
    assert.equal(await hosts(tab), 0, `${p} shows the code button`);
    await context.close();
  }
});

await check('SPA navigation through the page\'s own pushState: Settings → Home removes it, Home → Settings brings it back', async (start) => {
  const { tab } = await start('https://starlink.com/account/settings');
  await until(async () => (await hosts(tab)) === 1);
  await tab.evaluate(() => history.pushState({}, '', '/account/home'));
  await until(async () => (await hosts(tab)) === 0, 1500);
  await tab.evaluate(() => history.pushState({}, '', '/account/service-line/SL-DF-9566406-91967-76'));
  await tab.waitForTimeout(300);
  assert.equal(await hosts(tab), 0);
  await tab.evaluate(() => history.pushState({}, '', '/account/settings'));
  await until(async () => (await hosts(tab)) === 1, 1500);
  // Back to Home with the browser's own back/forward too.
  await tab.evaluate(() => history.back());
  await until(async () => (await hosts(tab)) === 0, 1500);
});

await check('no stale host: one an orphaned copy left on Home is removed, and Settings never shows two', async (start) => {
  const orphan = () => {
    const stale = document.createElement('div');
    stale.id = 'smh-host';
    stale.textContent = 'old copy';
    document.body.appendChild(stale);
  };
  const home = await start('https://starlink.com/account/home', { prepare: orphan });
  await until(async () => (await hosts(home.tab)) === 0, 1500);
  await home.context.close();
  const settings = await start('https://starlink.com/account/settings', { prepare: orphan });
  await until(async () => (await settings.tab.locator('#smh-button').count()) === 1);
  assert.equal(await hosts(settings.tab), 1);
  assert.ok(!(await settings.tab.locator('#smh-host').textContent()).includes('old copy'));
});

await check('inside the account Starlink\'s re-rendering is not watched; on a sign-in page a burst is coalesced', async (start) => {
  const burst = (tab) => tab.evaluate(async () => {
    window.__formChecks = 0;
    window.__hostLookups = 0;
    for (let i = 0; i < 200; i++) {
      document.body.appendChild(document.createElement('span'));
      await new Promise((r) => setTimeout(r, 2));
    }
    await new Promise((r) => setTimeout(r, 600));
    return window.__formChecks;
  });
  const account = await start('https://starlink.com/account/home');
  assert.equal(await burst(account.tab), 0, 'the account page ran sign-in form checks on its DOM changes');
  assert.equal(await account.tab.evaluate(() => window.__hostLookups), 0, 'the account page\'s DOM changes are still watched');
  await account.context.close();
  const login = await start('https://starlink.com/auth/verify', { prepare: () => {} });
  await until(async () => (await hosts(login.tab)) === 1);
  // Mounted: re-rendering asks nothing again.
  assert.equal(await burst(login.tab), 0, 'a mounted helper re-checked the form on every change');
});

await check('a sign-in form that renders late is still found — the DOM is watched outside the account', async (start) => {
  const { tab } = await start('https://starlink.com/auth/somewhere');
  await tab.waitForTimeout(300);
  assert.equal(await hosts(tab), 0);
  // Still waiting for a form: 200 changes are checked a handful of times, not 200.
  const checks = await tab.evaluate(async () => {
    window.__formChecks = 0;
    for (let i = 0; i < 200; i++) {
      document.body.appendChild(document.createElement('span'));
      await new Promise((r) => setTimeout(r, 2));
    }
    await new Promise((r) => setTimeout(r, 600));
    return window.__formChecks;
  });
  assert.ok(checks >= 1 && checks <= 12, `${checks} form checks for one burst`);
  await tab.evaluate(() => {
    const input = document.createElement('input');
    input.setAttribute('autocomplete', 'one-time-code');
    document.body.appendChild(input);
  });
  await until(async () => (await hosts(tab)) === 1, 1500);
});

await browser.close();
if (failures.length > 0) {
  console.error(`\n${failures.length} content-route case(s) failed`);
  process.exit(1);
}
console.log(`\n${passed} cases passed`);
