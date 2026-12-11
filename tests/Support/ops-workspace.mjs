/*
 * LEVANT's workspace controller, executed rather than read.
 *
 * The defect this exists for: the employee signed in, the login accelerator
 * sent the tab to Home before Starlink's session was ready, LEVANT's first
 * read got a "not ready" answer, drew it, and never read again — the line,
 * the serial and the account appeared only after «تحديث». Pinned here, under
 * fake time against a fake Starlink whose session comes up late:
 *
 *   - a not-ready answer is drawn as LOADING, never as a failure, and is read
 *     again on a bounded schedule (1, 2, 3, 5 s) — or at once when Starlink's
 *     own app reads successfully — until the page fills by itself;
 *   - the budget is finite: a session that never comes up costs a handful of
 *     reads and then the failure stands, with no timer left behind;
 *   - a real refusal is not retried; an empty list is confirmed once;
 *   - one line is selected, several are offered and none is assumed;
 *   - an answer for a page the employee left never draws;
 *   - one read fetches each URL once; details are read only when opened;
 *   - starting up is GET-only, and asks LEVANT only which account this is.
 *
 * Called by `UnifiedExtensionPackageTest`, which fails if this exits non-zero.
 *
 * argv: <path to the extension directory>
 */

import { strict as assert } from 'node:assert';
import { pathToFileURL } from 'node:url';
import path from 'node:path';

const dir = process.argv[2];
for (const file of [
  'strings.js', 'ops/account-context.js', 'ops/device-identity.js', 'ops/provider-snapshot.js',
  'ops/line-state.js', 'ops/provider-reads.js', 'ops/usage-analysis.js', 'ops/workspace-model.js', 'ops/workspace-controller.js',
]) {
  await import(pathToFileURL(path.join(dir, file)).href);
}

const W = globalThis.OPS_WORKSPACE;
const M = globalThis.OPS_WORKSPACE_MODEL;
const S = globalThis.EXT_STRINGS;
assert.ok(W && M && S, 'workspace modules did not publish');

const failures = [];
let passed = 0;
async function check(name, fn) {
  try {
    await fn();
    passed++;
    console.log(`  ok   ${name}`);
  } catch (e) {
    failures.push(name);
    console.log(`  FAIL ${name}: ${e.stack || e.message}`);
  }
}

const ACC = 'ACC-8550001-11111-12';
const HOME = 'https://starlink.com/account/home';

/** A terminal id shaped like Starlink's (three groups of eight hex digits), one per serial. */
// From the serial's END, where serials differ — two lines must never share a dish id here.
const utIdOf = (serial) => Array.from(serial).reverse().map((ch) => ch.charCodeAt(0).toString(16)).join('').padEnd(24, '0').slice(0, 24).replace(/^(.{8})(.{8})(.{8})$/, '$1-$2-$3');
const ROUTER = '0100000000000000010D2A00';

/** A service-line document's content, as the list and the line endpoint return it. */
const lineContent = (sl, serial, opts = {}) => ({
  serviceLineNumber: sl,
  accountReferenceId: opts.acc || ACC,
  canPauseService: true,
  userTerminals: [{
    dishSerialNumber: serial,
    serialNumber: 'KIT' + serial.slice(-6),
    userTerminalId: utIdOf(serial),
    active: true,
    // Stale on the live account (2025 for a dish online that morning): never read.
    lastConnected: '2025-08-20T18:09:05Z',
    isOffline: null,
    routers: [{ routerId: ROUTER, nickname: null, lastConnected: '2025-08-19T18:21:40Z' }],
  }],
  subscription: { productId: 'p-unl', productDescription: 'Roam - Unlimited', active: true, isSuspended: false, isPaused: false, endDate: null, canResumeService: false, canChangeService: true },
});

/** The URLs a read of the page may ask for. Anything else is a defect. */
const READ_URL = [
  /^\/api\/webagg\/v2\/accounts\/service-lines\?page=\d+&limit=10$/,
  /^\/api\/webagg\/v2\/accounts\/service-line\/SL-[\w-]+$/,
  /^\/api\/auth-rp\/auth\/user$/,
  /^\/api\/auth\/auth\/user$/,
  /^\/api\/auth\/v1\/current-user$/,
  /^\/api\/accounts\/v3\/accounts\/contact$/,
  /^\/api\/webagg\/v3\/accounts\/contacts\?page=0&limit=100$/,
  /^\/api\/webagg\/v1\/public\/subscriptions\/query\?limit=1$/,
  /^\/api\/webagg\/v1\/public\/billing\/payable-balances$/,
  /^\/api\/webagg\/v1\/payment-method\/default$/,
  /^\/api\/accounts\/v1\/accounts\/customer-details\/obligations$/,
  /^\/api\/webagg\/v1\/public\/outages$/,
  /^\/api\/accounts\/v1\/accounts\/ACC-[\w-]+\/active-suspension-categories$/,
  /^\/api\/accounts\/v1\/public\/roam-restriction\/SL-[\w-]+$/,
  /^\/api\/accounts\/v2\/accounts\?accountNumber=ACC-[\w-]+$/,
  /^\/api\/telemetryagg\/v1\/data-usage\/account\/ACC-[\w-]+\/service-line\/SL-[\w-]+\/annotated$/,
  /^\/api\/webagg\/v1\/public\/payments\/account\/ACC-[\w-]+\?limit=10&page=0&orderByDesc=true$/,
  /^\/api\/webagg\/v1\/public\/subscriptions\/change-options\/SL-[\w-]+$/,
  /^\/api\/webagg\/v1\/public\/orders\/customer-account$/,
];

/**
 * A fake Starlink: `ready` decides whether the session answers yet. Before it
 * is ready the list and the logins answer as a half-built session does.
 */
function world(opts = {}) {
  const w = {
    ready: opts.ready !== undefined ? opts.ready : true,
    notReady: opts.notReady || 'http_401',
    lines: opts.lines || [lineContent('SL-6230001-80', '4PBA068083778CT')],
    listError: opts.listError || null,
    calls: [],
    telemetry: [],
    // Lines whose plan includes an allowance, and dishes Starlink has rate-limited.
    capped: new Set(),
    limitedDishes: new Set(),
    hold: null,
    holdPayments: null,
    paid: 95,
  };
  w.get = async (url) => {
    w.calls.push(url);
    assert.ok(READ_URL.some((re) => re.test(url)), `read an unexpected URL: ${url}`);
    // What Starlink holds when the request is MADE is what it answers with.
    const lines = w.lines;
    const ready = w.ready;
    const paid = w.paid;
    if (w.hold && url.includes('service-lines')) await w.hold;
    if (w.holdUsage && url.includes('data-usage')) await w.holdUsage;
    // «تحليل الاستهلاك»: a line's billing-cycle history, as the live document carries it.
    if (url.includes('data-usage') && w.usageFails) throw new Error('HTTP 503');
    if (url.includes('data-usage') && w.usageHistory) {
      const sl = (/service-line\/(SL-[\w-]+)\//.exec(url) || [])[1];
      return { content: { servicePlan: { usageLimitGB: 0 }, billingCyclesAnnotated: w.usageHistory[sl] || [] } };
    }
    if (w.holdPayments && url.includes('payments/account')) await w.holdPayments;
    const sessionUrl = /service-lines\?|\/auth\/user$/.test(url);
    if (!ready && sessionUrl) {
      if (w.notReady === 'html') throw new SyntaxError('Unexpected token < in JSON');
      // 0.13.1: what ops.js's read gives up with when Starlink does not answer.
      if (w.notReady === 'timeout') throw new DOMException('signal timed out', 'TimeoutError');
      if (w.notReady === 'empty' && url.includes('service-lines')) return { content: { results: [], isLastPage: true } };
      throw new Error('HTTP 401');
    }
    if (url.includes('service-lines?')) {
      if (w.listError) throw new Error(w.listError);
      return { content: { results: lines, isLastPage: true, totalCount: lines.length } };
    }
    if (url.includes('/auth/user')) return { email: 'ahmadsyria271@shamstar.site' };
    const one = /service-line\/(SL-[\w-]+)$/.exec(url);
    if (one) {
      const line = lines.find((l) => l.serviceLineNumber === one[1]);
      if (!line) throw new Error('HTTP 404');
      return { content: line };
    }
    if (url.endsWith('/accounts/contact')) return { content: [{ accountNumber: ACC, accountName: 'CUSTOMER', billingDayOfMonth: 13 }] };
    if (url.includes('/accounts/contacts?')) return { content: { results: [{ email: 'bg-13@shamstar.site', roles: ['Admin'] }] } };
    if (url.includes('subscriptions/query')) return { content: { customerAccountId: ACC, previousDueDate: '2026-09-13T00:00:00', nextDueDate: '2026-10-13T00:00:00', billingDayOfMonth: 13 } };
    if (url.includes('payable-balances')) return { content: { balances: [{ dueAmount: 0, isoCurrencyCode: 'EUR' }] } };
    if (url.includes('payment-method/default')) return { content: { cardType: 'Visa', last4: '4242', holder: 'X' } };
    if (url.includes('obligations')) return { content: [] };
    if (url.includes('outages')) return { content: null };
    if (url.includes('active-suspension-categories')) {
      const acc = (/accounts\/(ACC-[\w-]+)\/active-suspension-categories/.exec(url) || [])[1];
      return { content: { activeSuspensionCategories: (w.suspensions && w.suspensions[acc]) || [] } };
    }
    // The roam/travel read (0.14.0): null content means no restriction, the
    // common case; a test sets `w.roam` for the selected line to simulate one.
    if (url.includes('roam-restriction')) {
      const sl = (/roam-restriction\/(SL-[\w-]+)/.exec(url) || [])[1];
      return { content: (w.roam && w.roam[sl]) || null };
    }
    if (url.includes('/v2/accounts?accountNumber=')) return { content: { dataSharingPreference: 200 } };
    if (url.includes('data-usage') && w.capped.has((/service-line\/(SL-[\w-]+)\//.exec(url) || [])[1])) {
      // A Roam 100 GB line that used its whole allowance (live shape, 2026-10-03).
      return { content: {
        overageProductSummaryLine: null,
        servicePlan: { productId: 'roam-100', usageLimitGB: 100 },
        billingCyclesAnnotated: [{ startDate: '2027-01-13T00:00:00+00:00', endDate: '2027-02-13T00:00:00+00:00', totalAmountGB: 110.72, dataUsageSummaryLines: [{ summaryLineType: 1, dataBucketIndex: 2, consumedAmountGB: 10.72 }, { summaryLineType: 6, dataBucketIndex: 0, consumedAmountGB: 100 }] }],
      } };
    }
    if (url.includes('data-usage')) {
      return { content: {
        overageProductSummaryLine: { name: 'Ocean Mode', summaryLineType: 2, consumedAmountGB: 0, usageLimitGB: 0, isOptedIntoOverage: false, pricePerGB: 1.91, isoCurrencyCode: 'EUR' },
        // The fake clock reads 2027-01-15.
        billingCyclesAnnotated: [{ startDate: '2027-01-13T00:00:00+00:00', endDate: '2027-02-13T00:00:00+00:00', totalAmountGB: 12.34, dataUsageSummaryLines: [{ summaryLineType: 1, usageLimitGB: 0, consumedAmountGB: 12.34 }] }],
      } };
    }
    if (url.endsWith('/current-user')) return { content: { name: 'NAME', email: 'person@example.com', phoneNumber: '+1' } };
    if (url.includes('payments/account')) return { content: { results: [{ paymentDate: '2026-09-13T08:00:00', amount: paid, isoCurrencyCode: 'EUR', status: 'Captured', failed: false, customerEmail: 'x@y', customerPhone: '1', paymentMethod: 'Visa 4242' }] } };
    if (url.includes('change-options')) return { content: { currentProduct: { productId: 'p-unl' }, changeOptions: [] } };
    if (url.includes('orders')) return { content: { results: [] } };
    throw new Error('HTTP 404');
  };
  return w;
}

/** Fake time: timers run only when the test advances the clock. */
function clock() {
  const c = { t: 1_800_000_000_000, timers: [], seq: 0 };
  c.now = () => c.t;
  c.setTimer = (fn, ms) => { const id = ++c.seq; c.timers.push({ id, at: c.t + ms, fn }); return id; };
  c.clearTimer = (id) => { c.timers = c.timers.filter((x) => x.id !== id); };
  c.advance = async (ms) => {
    const end = c.t + ms;
    for (;;) {
      await settle();
      const due = c.timers.filter((x) => x.at <= end).sort((a, b) => a.at - b.at)[0];
      if (!due) break;
      c.timers = c.timers.filter((x) => x !== due);
      c.t = due.at;
      due.fn();
    }
    c.t = end;
    await settle();
  };
  return c;
}
const settle = async () => { for (let i = 0; i < 30; i++) await Promise.resolve(); await new Promise((r) => setImmediate(r)); };

function setup(opts = {}) {
  const w = world(opts);
  const c = clock();
  const page = { href: opts.href || HOME, on: true };
  const draws = [];
  const details = [];
  const worker = [];
  let readiness = null;
  const panel = {
    minimized: false,
    loading: (ctx) => draws.push({ kind: 'loading', ctx }),
    show: (model, answers) => draws.push({ kind: 'show', model, answers }),
    showDetails: (tab, model) => details.push({ tab, model }),
    isMinimized: () => panel.minimized,
  };
  const io = {
    get: w.get,
    telemetry: async (ids) => {
      w.telemetry.push(ids);
      return {
        data: {
          values: ids.map((id) => (id.startsWith('ut') ? ['u', 1800000000000 * 1e6, id, 55232, '2026.09.18', w.limitedDishes.has(id) ? [97] : []] : ['r', 1800000000000 * 1e6, id, 90061, 10, []])),
          columnNamesByDeviceType: { u: ['DeviceType', 'UtcTimestampNs', 'DeviceId', 'Uptime', 'RunningSoftwareVersion', 'ActiveAlerts'], r: ['DeviceType', 'UtcTimestampNs', 'DeviceId', 'WifiUptimeS', 'Clients', 'ActiveAlerts'] },
        },
        metadata: { enums: { AlertsByDeviceType: { u: { 97: 'data_overage_rate_limited' }, r: {} } } },
      };
    },
    worker: async (type, payload) => { worker.push({ type, payload }); return { ok: true, account: { account_number: '271', details: null } }; },
    href: () => page.href,
    onPage: () => page.on,
    panel,
    availability: async () => ({ 'ops.syncLevant': { ok: true } }),
    reactivationForDisplay: async () => ({ ok: true }),
    strings: S,
    formatInstant: (iso) => iso,
    formatMoney: (n, cur) => `${n} ${cur}`,
    version: '0.10.0',
    setTimer: c.setTimer,
    clearTimer: c.clearTimer,
    now: c.now,
    observeReadiness: (cb) => { readiness = cb; return () => { readiness = null; }; },
  };
  const ctl = W.createController(io);
  return {
    w, c, page, draws, details, worker, panel, ctl, io,
    fireReady: (startedAt) => readiness && readiness(startedAt === undefined ? c.t : startedAt),
    hasReadiness: () => readiness !== null,
    lastShow: () => [...draws].reverse().find((d) => d.kind === 'show'),
    listReads: () => w.calls.filter((u) => u.includes('service-lines?')).length,
  };
}

const rowValue = (model, labelKey) => {
  const row = model.provider.find((r) => r.label === S[labelKey]);
  assert.ok(row, `no row ${labelKey}`);
  return row.value;
};
/** Did anything the screen drew say a read FAILED? */
const drewFailure = (draws) => draws.some((d) => d.kind === 'show' && (
  d.model.starlinkStatus === S.overlay_starlink_lines_unreadable
  || d.model.provider.some((r) => r.value.kind === 'unreadable')));

await check('a session that comes up late fills the page by itself, and nothing says it failed meanwhile', async () => {
  const t = setup({ ready: false });
  void t.ctl.arrive();
  await t.c.advance(0);
  assert.equal(t.draws[0].kind, 'loading');
  assert.equal(t.draws.filter((d) => d.kind === 'show').length, 0, 'drew a not-ready answer');
  await t.c.advance(1000);           // retry 1: still not ready
  await t.c.advance(1500);           // session comes up at 2.5 s
  t.w.ready = true;
  await t.c.advance(500);            // retry 2 at 3 s: ready
  await t.c.advance(100);
  const shown = t.lastShow();
  assert.ok(shown, 'never drew the account');
  assert.equal(rowValue(shown.model, 'overlay_field_service_line').text, 'SL-6230001-80');
  assert.equal(rowValue(shown.model, 'overlay_field_serial').text, '4PBA068083778CT');
  assert.equal(rowValue(shown.model, 'overlay_field_kit').text, 'KIT3778CT');
  assert.equal(rowValue(shown.model, 'overlay_field_ut').text, utIdOf('4PBA068083778CT'));
  assert.ok(rowValue(shown.model, 'overlay_field_dish_report').text.includes('2027-01-15T08:00:00.000Z'));
  // The telemetry query named exactly this line's dish and router, as Starlink's page does.
  assert.deepEqual(t.w.telemetry, [['ut' + utIdOf('4PBA068083778CT'), 'Router-' + ROUTER]]);
  assert.equal(rowValue(shown.model, 'overlay_field_plan').text, 'Roam - Unlimited');
  assert.equal(rowValue(shown.model, 'overlay_field_acc').text, ACC);
  assert.equal(rowValue(shown.model, 'overlay_field_cycle').text, '2026-09-13 → 2026-10-12');
  assert.equal(rowValue(shown.model, 'overlay_field_payment_due').text, '2026-09-13');
  assert.equal(rowValue(shown.model, 'overlay_field_payment_method').text, S.overlay_payment_method_present);
  assert.equal(rowValue(shown.model, 'overlay_field_usage').text, '12.3 GB');
  assert.equal(shown.model.starlinkStatus, S.overlay_starlink_ok);
  assert.equal(drewFailure(t.draws), false, 'a not-ready answer was drawn as a failure');
  assert.equal(t.ctl.currentLineContext().serviceLineId, 'SL-6230001-80');
  assert.equal(t.ctl.currentLineContext().settled, true);
  // Nothing keeps reading once the page is settled.
  const reads = t.w.calls.length;
  await t.c.advance(10 * 60 * 1000);
  t.fireReady();
  await settle();
  assert.equal(t.w.calls.length, reads, 'read again after the page settled');
  assert.equal(t.c.timers.length, 0, 'a timer outlived the bootstrap');
  assert.equal(t.hasReadiness(), false, 'still watching Starlink after the page settled');
});

for (const notReady of ['html', 'empty']) {
  await check(`a half-built session answering ${notReady === 'html' ? 'a login page' : 'an empty list'} is "not ready", not "no lines"`, async () => {
    const t = setup({ ready: false, notReady });
    void t.ctl.arrive();
    await t.c.advance(0);
    await t.c.advance(1000);
    t.w.ready = true;
    await t.c.advance(2000);
    const shown = t.lastShow();
    assert.equal(rowValue(shown.model, 'overlay_field_serial').text, '4PBA068083778CT');
    assert.equal(drewFailure(t.draws), false);
    assert.ok(!t.draws.some((d) => d.kind === 'show' && d.model.starlinkStatus === S.overlay_starlink_no_lines), 'drew "no lines" for a session that was not up');
  });
}

// 0.13.1: a read that never answered used to hold the bootstrap for minutes;
// ops.js now gives up on it, and the give-up is "not ready yet" — loading, and
// read again on the same schedule — never a failure and never the end.
await check('a read that timed out is "not ready": loading, read again, and the page fills', async () => {
  const t = setup({ ready: false, notReady: 'timeout' });
  void t.ctl.arrive();
  await t.c.advance(0);
  assert.equal(t.draws[0].kind, 'loading');
  await t.c.advance(1000);           // retry 1: still timing out
  t.w.ready = true;                  // a fresh read answers
  await t.c.advance(2000);           // retry 2
  await t.c.advance(100);
  const shown = t.lastShow();
  assert.ok(shown, 'a timed-out read was never read again');
  assert.equal(rowValue(shown.model, 'overlay_field_service_line').text, 'SL-6230001-80');
  assert.equal(drewFailure(t.draws), false, 'a timed-out read was drawn as a failure');
});

await check('Starlink\'s own successful read starts LEVANT\'s at once, without waiting out the delay', async () => {
  const t = setup({ ready: false });
  void t.ctl.arrive();
  await t.c.advance(0);
  assert.equal(t.listReads(), 1);
  await t.c.advance(300);
  t.w.ready = true;
  t.fireReady(t.c.t);                // the page's own list read just succeeded
  await t.c.advance(0);
  assert.equal(t.listReads(), 2, 'readiness did not start a read');
  assert.equal(rowValue(t.lastShow().model, 'overlay_field_service_line').text, 'SL-6230001-80');
  assert.ok(t.c.t < t.c.t + 1, 'sanity');
});

await check('a read that started before LEVANT\'s own "not ready" answer proves nothing', async () => {
  const t = setup({ ready: false });
  const before = t.c.t - 1;
  void t.ctl.arrive();
  await t.c.advance(0);
  t.fireReady(before);
  await t.c.advance(0);
  assert.equal(t.listReads(), 1, 'an older read was taken as readiness');
});

await check('a session that never comes up costs a bounded number of reads, then the failure stands', async () => {
  const t = setup({ ready: false });
  void t.ctl.arrive();
  for (let i = 0; i < 20; i++) {
    await t.c.advance(1000);
    t.fireReady(t.c.t);
  }
  await t.c.advance(10 * 60 * 1000);
  const max = 1 + W.RETRY_DELAYS_MS.length + W.READY_READS;
  assert.ok(t.listReads() <= max, `${t.listReads()} list reads, budget ${max}`);
  assert.ok(t.listReads() >= 1 + W.RETRY_DELAYS_MS.length, 'gave up before the budget');
  assert.equal(t.c.timers.length, 0, 'a timer is still pending');
  const shown = t.lastShow();
  assert.ok(shown, 'the failure was never drawn');
  assert.equal(shown.model.starlinkStatus, S.overlay_starlink_lines_unreadable);
  assert.equal(t.ctl.currentLineContext().verdict, 'transient');
  // A person's «تحديث» is a new bootstrap, with a new budget.
  const before = t.listReads();
  t.w.ready = true;
  void t.ctl.refresh();
  await t.c.advance(100);
  assert.equal(t.listReads(), before + 1);
  assert.equal(rowValue(t.lastShow().model, 'overlay_field_service_line').text, 'SL-6230001-80');
});

await check('the retries keep their schedule: 1, 2, 3 and 5 seconds', async () => {
  const t = setup({ ready: false });
  void t.ctl.arrive();
  await t.c.advance(0);
  const at = [];
  let last = t.listReads();
  for (let ms = 0; ms < 90000; ms += 100) {
    await t.c.advance(100);
    if (t.listReads() !== last) { at.push(ms + 100); last = t.listReads(); }
  }
  assert.deepEqual(at, [1000, 3000, 6000, 11000]);
  assert.deepEqual([...W.RETRY_DELAYS_MS], [1000, 2000, 3000, 5000]);
  assert.equal(W.READY_READS, 2);
  assert.equal(W.READY_WINDOW_MS, 30000);
});

await check('a real refusal is not retried', async () => {
  const t = setup({ listError: 'HTTP 404' });
  void t.ctl.arrive();
  await t.c.advance(30000);
  assert.equal(t.listReads(), 1);
  assert.equal(t.lastShow().model.starlinkStatus, S.overlay_starlink_lines_unreadable);
  assert.equal(t.ctl.currentLineContext().verdict, 'failed');
});

await check('an empty list is confirmed once, then believed', async () => {
  const t = setup({ lines: [] });
  void t.ctl.arrive();
  await t.c.advance(0);
  assert.equal(t.listReads(), 1);
  assert.equal(t.draws.filter((d) => d.kind === 'show').length, 0, 'believed the first empty list');
  await t.c.advance(1000);
  assert.equal(t.listReads(), 2);
  assert.equal(t.lastShow().model.starlinkStatus, S.overlay_starlink_no_lines);
  await t.c.advance(60000);
  assert.equal(t.listReads(), 2, 'kept reading an account with no line');
});

await check('one line is selected; several are offered and none is assumed', async () => {
  const two = [lineContent('SL-1000001-11', '4PBA000000001AA'), lineContent('SL-1000002-22', 'M1HT00000002')];
  const t = setup({ lines: two });
  void t.ctl.arrive();
  await t.c.advance(100);
  const m = t.lastShow().model;
  assert.deepEqual(m.lines.map((l) => [l.id, l.selected]), [['SL-1000001-11', false], ['SL-1000002-22', false]]);
  assert.equal(rowValue(m, 'overlay_field_serial').kind, 'pending');
  assert.ok(!t.w.calls.some((u) => /service-line\/SL-/.test(u)), 'read a line nobody chose');
  assert.ok(!t.w.calls.some((u) => u.includes('data-usage')), 'read usage for a line nobody chose');
  assert.deepEqual(t.w.telemetry, [], 'asked for the telemetry of a line nobody chose');
  assert.equal(t.ctl.currentLineContext().serviceLineId, null);

  // A line from somewhere else is not a choice.
  assert.equal(t.ctl.chooseLine('SL-9999999-99'), null);
  void t.ctl.chooseLine('SL-1000002-22');
  await t.c.advance(100);
  const picked = t.lastShow().model;
  assert.deepEqual(picked.lines.map((l) => l.selected), [false, true]);
  assert.equal(rowValue(picked, 'overlay_field_serial').text, 'M1HT00000002');
  assert.ok(t.w.calls.includes('/api/webagg/v2/accounts/service-line/SL-1000002-22'));
  assert.ok(!t.w.calls.includes('/api/webagg/v2/accounts/service-line/SL-1000001-11'));
});

await check('an answer for a page the employee already left never draws', async () => {
  const t = setup();
  let release;
  t.w.hold = new Promise((r) => { release = r; });
  void t.ctl.arrive();
  await t.c.advance(0);
  t.page.href = 'https://starlink.com/account/home?accountNumber=ACC-1111111-22222-33';
  t.w.hold = null;
  t.w.lines = [lineContent('SL-7777777-77', '4PBA077777777AA', { acc: 'ACC-1111111-22222-33' })];
  void t.ctl.arrive();
  release();
  await t.c.advance(100);
  const shown = t.draws.filter((d) => d.kind === 'show');
  assert.ok(shown.length > 0);
  for (const d of shown) {
    assert.notEqual(rowValue(d.model, 'overlay_field_service_line').text, 'SL-6230001-80', 'drew the old page');
    // The old page's lines read against the new address are "another account".
    assert.notEqual(d.model.starlinkStatus, S.overlay_starlink_mismatch, 'drew the old page\'s answer');
  }
  assert.equal(rowValue(t.lastShow().model, 'overlay_field_service_line').text, 'SL-7777777-77');
  assert.equal(t.ctl.currentLineContext().serviceLineId, 'SL-7777777-77', 'the old page\'s answer replaced the new line');
});

await check('leaving the page stops a pending retry', async () => {
  const t = setup({ ready: false });
  void t.ctl.arrive();
  await t.c.advance(0);
  t.page.on = false;
  t.ctl.leave();
  assert.equal(t.c.timers.length, 0, 'leaving kept the retry timer');
  assert.equal(t.hasReadiness(), false, 'leaving kept watching Starlink');
  await t.c.advance(30000);
  assert.equal(t.listReads(), 1);
  assert.equal(t.c.timers.length, 0);
});

await check('one read fetches each URL once', async () => {
  const t = setup();
  void t.ctl.arrive();
  await t.c.advance(100);
  const counts = new Map();
  for (const u of t.w.calls) counts.set(u, (counts.get(u) || 0) + 1);
  for (const [u, n] of counts) assert.equal(n, 1, `${u} fetched ${n} times in one read`);
});

await check('starting up reads, and asks LEVANT only which account this is', async () => {
  const t = setup();
  void t.ctl.arrive();
  await t.c.advance(100);
  // Every request went through the GET door (the fake asserts each URL);
  // nothing on the way can name a write.
  assert.ok(!t.w.calls.some((u) => /update|resume|cancel|delete|payment-method\/(?!default)|purchase|pay\b/i.test(u)), 'a write-shaped URL');
  assert.deepEqual([...new Set(t.worker.map((x) => x.type))], ['opsAccountContext']);
  // Details are not read until a tab is opened.
  for (const re of ['payments/account', 'change-options', 'orders']) assert.ok(!t.w.calls.some((u) => u.includes(re)), `${re} read before its tab opened`);
});

await check('a details tab is read when opened, once, and forgotten with the read', async () => {
  const t = setup();
  void t.ctl.arrive();
  await t.c.advance(100);
  t.ctl.openDetails('payments');
  await t.c.advance(0);
  assert.equal(t.details[0].model.state, 'loading');
  const table = t.details[t.details.length - 1].model;
  assert.equal(table.state, 'table');
  assert.equal(table.rows[0].cells[1], '95 EUR');
  assert.ok(!JSON.stringify(table).includes('4242') && !JSON.stringify(table).includes('x@y'), 'a payment row carried card or customer data');
  const n = t.w.calls.filter((u) => u.includes('payments/account')).length;
  const drawn = t.details.length;
  t.ctl.openDetails('payments');
  await t.c.advance(0);
  assert.deepEqual(t.details.slice(drawn).map((d) => d.model.state), ['table'], 'an open tab was loaded again');
  assert.equal(t.w.calls.filter((u) => u.includes('payments/account')).length, n, 'read an open tab twice');
  t.ctl.openDetails('not-a-tab');
  // A new read forgets what the old one fetched.
  void t.ctl.refresh();
  await t.c.advance(100);
  assert.equal(t.w.calls.filter((u) => u.includes('payments/account')).length, n + 1, 'the open tab was not read again with the page');
});

await check('payment method is presence only, whatever Starlink sends', async () => {
  const t = setup();
  void t.ctl.arrive();
  await t.c.advance(100);
  const m = t.lastShow().model;
  const text = JSON.stringify(m);
  assert.ok(!/Visa|4242/.test(text), 'card details reached the screen');
  assert.equal(rowValue(m, 'overlay_field_payment_method').text, S.overlay_payment_method_present);
});

await check('an action asked during start-up waits for nobody and does not overwrite a settled answer', async () => {
  const t = setup({ ready: false });
  void t.ctl.arrive();
  await t.c.advance(0);
  assert.equal(await t.ctl.ensureServiceLine(), null);
  assert.equal(t.ctl.currentLineContext().verdict, 'transient');
  t.w.ready = true;
  await t.c.advance(1000);
  assert.equal(await t.ctl.ensureServiceLine(), 'SL-6230001-80');
  t.w.ready = false;
  assert.equal(await t.ctl.ensureServiceLine(), 'SL-6230001-80', 'a settled answer was re-read');
});

await check('a minimized LEVANT reads nothing until a person restores it', async () => {
  const t = setup();
  t.panel.minimized = true;
  void t.ctl.arrive();
  await t.c.advance(5000);
  assert.equal(t.w.calls.length, 0);
  t.panel.minimized = false;
  void t.ctl.refresh();
  await t.c.advance(100);
  assert.ok(t.listReads() === 1);
});

await check('a details answer for an older read is never drawn over the newer one', async () => {
  const t = setup();
  void t.ctl.arrive();
  await t.c.advance(100);
  let release;
  t.w.holdPayments = new Promise((r) => { release = r; });
  t.ctl.openDetails('payments');
  await t.c.advance(0);
  t.w.holdPayments = null;
  t.w.paid = 50;
  void t.ctl.refresh();
  await t.c.advance(100);
  release();
  await t.c.advance(100);
  const tables = t.details.filter((d) => d.model.state === 'table');
  assert.ok(tables.length > 0);
  assert.equal(tables[tables.length - 1].model.rows[0].cells[1], '50 EUR', 'the older answer was drawn last');
  assert.ok(!tables.some((d) => d.model.rows[0].cells[1] === '95 EUR'), 'the older read\'s answer was drawn');
});

await check('a "not ready" answer from an action never replaces the page\'s settled line', async () => {
  const t = setup({ ready: false });
  void t.ctl.arrive();
  await t.c.advance(0);
  let release;
  t.w.hold = new Promise((r) => { release = r; });
  const pending = t.ctl.ensureServiceLine();   // made while Starlink was not ready
  await t.c.advance(0);
  t.w.hold = null;
  t.w.ready = true;
  await t.c.advance(1000);                    // the page's retry settles meanwhile
  assert.equal(t.ctl.currentLineContext().settled, true);
  release();
  assert.equal(await pending, 'SL-6230001-80');
  assert.equal(t.ctl.currentLineContext().settled, true, 'a stale answer replaced the settled line');
});

await check('a late answer for the page the employee left changes nothing about the new page\'s start-up', async () => {
  const t = setup();
  let release;
  t.w.hold = new Promise((r) => { release = r; });
  void t.ctl.arrive();                 // the old page's list read is in flight
  await t.c.advance(0);
  t.w.hold = null;
  t.w.ready = false;                   // the new page arrives on a session not up yet
  t.page.href = 'https://starlink.com/account/home?accountNumber=ACC-1111111-22222-33';
  void t.ctl.arrive();
  await t.c.advance(0);
  release();                           // the old page's answer lands now
  await t.c.advance(0);
  assert.equal(t.ctl.currentLineContext(), null, 'the old page\'s answer became this page\'s');
  assert.equal(t.hasReadiness(), true, 'the old answer stopped the new page watching for Starlink');
  assert.equal(t.c.timers.length, 1, 'the new page\'s retry was lost');
  t.w.lines = [lineContent('SL-7777777-77', '4PBA077777777AA', { acc: 'ACC-1111111-22222-33' })];
  t.w.ready = true;
  await t.c.advance(1000);
  assert.equal(rowValue(t.lastShow().model, 'overlay_field_service_line').text, 'SL-7777777-77');
});

await check('device health reads the same telemetry answer the screen used — one query per read, none for the details', async () => {
  const t = setup();
  void t.ctl.arrive();
  await t.c.advance(100);
  assert.equal(t.w.telemetry.length, 1);
  t.ctl.openDetails('device');
  await t.c.advance(0);
  const model = t.details[t.details.length - 1].model;
  assert.equal(model.state, 'pairs');
  assert.ok(model.rows.some((r) => r.label === S.overlay_dev_dish_report));
  assert.equal(t.w.telemetry.length, 1, 'the details tab asked Starlink again');
  // A refresh is a new read: one more query, not two.
  void t.ctl.refresh();
  await t.c.advance(100);
  assert.equal(t.w.telemetry.length, 2);
});

await check('a failed telemetry query is "unreadable" for the device rows and nothing else', async () => {
  const t = setup();
  t.io.telemetry = async () => { throw new Error('HTTP 403'); };
  void t.ctl.arrive();
  await t.c.advance(100);
  const m = t.lastShow().model;
  assert.equal(rowValue(m, 'overlay_field_dish_report').kind, 'unreadable');
  assert.equal(rowValue(m, 'overlay_field_serial').text, '4PBA068083778CT');
  assert.equal(m.starlinkStatus, S.overlay_starlink_ok);
});

const priorityAlert = (model) => model.alerts.find((a) => a.title === S.overlay_alert_priority_exhausted);

await check('out of priority data belongs to its own line: picking a healthy line never keeps the warning', async () => {
  const limited = lineContent('SL-1000001-11', '4PBA000000001AA');
  const healthy = lineContent('SL-1000002-22', '4PBA000000002BB');
  const t = setup({ lines: [limited, healthy] });
  t.w.capped.add('SL-1000001-11');
  t.w.limitedDishes.add('ut' + utIdOf('4PBA000000001AA'));
  void t.ctl.arrive();
  await t.c.advance(100);
  assert.equal(priorityAlert(t.lastShow().model), undefined, 'a warning before any line was picked');
  void t.ctl.chooseLine('SL-1000001-11');
  await t.c.advance(100);
  let m = t.lastShow().model;
  assert.ok(priorityAlert(m), 'the limited line drew no warning');
  assert.equal(rowValue(m, 'overlay_field_provider_status').text, S.overlay_provider_active, 'rate-limited was drawn as a status');
  assert.equal(rowValue(m, 'overlay_field_priority_data').text, S.overlay_priority_of.replace('{used}', '⁦100 GB⁩').replace('{allowance}', '⁦100 GB⁩'));
  void t.ctl.chooseLine('SL-1000002-22');
  await t.c.advance(100);
  m = t.lastShow().model;
  assert.equal(priorityAlert(m), undefined, 'the other line\'s warning leaked');
  assert.ok(!m.provider.some((r) => r.label === S.overlay_field_speed), 'a healthy unlimited line drew a speed row');
  // Each line's telemetry named that line's dish alone.
  assert.deepEqual(t.w.telemetry.map((ids) => ids[0]), ['ut' + utIdOf('4PBA000000001AA'), 'ut' + utIdOf('4PBA000000002BB')]);
});

await check('the warning clears on the next read once Starlink drops its alert — and nothing was written to find out', async () => {
  const t = setup();
  t.w.capped.add('SL-6230001-80');
  t.w.limitedDishes.add('ut' + utIdOf('4PBA068083778CT'));
  void t.ctl.arrive();
  await t.c.advance(100);
  assert.ok(priorityAlert(t.lastShow().model));
  t.w.limitedDishes.clear();
  t.w.capped.clear();
  void t.ctl.refresh();
  await t.c.advance(100);
  assert.equal(priorityAlert(t.lastShow().model), undefined, 'the warning outlived Starlink\'s alert');
  // Reads only: every request went through the GET door or the telemetry query.
  assert.ok(t.w.calls.every((u) => READ_URL.some((re) => re.test(u))));
  assert.deepEqual([...new Set(t.worker.map((x) => x.type))], ['opsAccountContext']);
});

// ---- Starlink's live plan against LEVANT's record ---------------------------

const PRODUCT_100 = 'cy-consumer-subscription-roam-100-0526';
const PRODUCT_UNL = 'cy-consumer-subscription-mini-mobile-regional-increased-0526';
const onProduct = (line, productId, description) => ({ ...line, subscription: { ...line.subscription, productId, productDescription: description } });
const planAlert = (model) => model.alerts.find((a) => a.title === S.overlay_alert_plan_mismatch);

/**
 * LEVANT's comparison of its stored serial / KIT / UT with the page's (the
 * server's `DeviceIdentityComparison`, here by plain equality): a field
 * `record.device` does not override is stored as the page reports it.
 */
function compareDevice(identity, storedOverride) {
  const live = identity ? { serial: identity.dishSerialNumber, kit: identity.kitNumber, ut: identity.userTerminalId } : {};
  const fields = {};
  for (const key of ['serial', 'kit', 'ut']) {
    const provider = live[key] || null;
    const stored = key in storedOverride ? storedOverride[key] : provider;
    fields[key] = { state: provider === null ? 'unknown' : provider === stored ? 'same' : 'different', provider, stored };
  }
  // The server's rule: one identifier the same, or nothing stored, is the recorded dish.
  const values = Object.values(fields);
  return { physical_match: values.some((f) => f.state === 'same') || values.every((f) => f.stored === null), fields };
}

/**
 * LEVANT's verdict (`ProviderConvergence`) over the two fields these fixtures
 * vary — the plan and the device — everything else agreeing. Given only for
 * a page that sent its snapshot: without one, LEVANT judges nothing, and the
 * chip can never turn green (0.10.10).
 */
function verdictOf(snapshot, live, stored, device) {
  if (!snapshot || typeof snapshot !== 'object') return undefined;
  const fields = { plan: { state: !live || !stored ? 'unknown' : live === stored ? 'same' : 'different', reason: null, values_hidden: false, provider: live, levant: stored } };
  for (const [key, f] of Object.entries(device.fields)) {
    const state = f.state === 'unknown' ? 'not_reported' : f.state === 'different' ? (device.physical_match ? 'different' : 'review') : 'same';
    fields[key] = { state, reason: null, values_hidden: false, provider: f.provider, levant: f.stored };
  }
  const states = Object.values(fields).map((f) => f.state);
  const state = states.includes('review') ? 'review' : states.includes('different') ? 'mismatch' : states.includes('unknown') ? 'unknown' : 'synced';
  return { state, reason: null, fields };
}

/**
 * LEVANT as the server answers: it names the live plan from the product the
 * page sent (the server's mapping; here a table of the two ids), and returns
 * what it recorded — which a test changes to play a sync — with its verdict.
 */
function levantRecording(t, record) {
  t.io.worker = async (type, payload) => {
    t.worker.push({ type, payload });
    const id = payload.plan ? payload.plan.productId : null;
    const live = id === PRODUCT_100 ? '100gb' : id === PRODUCT_UNL ? 'unlimited' : null;
    const stored = record.stored[payload.identity ? payload.identity.accountReferenceId : ''] ?? record.stored.default;
    const device = compareDevice(payload.identity, record.device || {});
    return {
      ok: true,
      account: { account_number: record.number || '271', details: {
        account_name: 'LEVANT', service_status: 'فعال', payment_due_date: null, financial: null, open_plan_change: null,
        plan: { package: stored, source: 'financial_value' }, last_synced_at: record.lastSync || null,
        device_comparison: device,
        convergence: verdictOf(payload.snapshot, live, stored, device),
      } },
      providerPlan: payload.plan ? { package: live } : null,
    };
  };
}

await check('Starlink 100 GB, LEVANT the open package: warned; a sync that lands clears it on the re-read, with no reload', async () => {
  const t = setup({ lines: [onProduct(lineContent('SL-6230001-80', '4PBA068083778CT'), PRODUCT_100, 'Roam - 100 GB')] });
  const record = { stored: { default: 'unlimited' } };
  levantRecording(t, record);
  void t.ctl.arrive();
  await t.c.advance(100);
  let m = t.lastShow().model;
  assert.ok(planAlert(m), 'no mismatch warning');
  assert.equal(m.levantStatus, S.overlay_state_needs_sync);
  assert.equal(m.state, M.STATE.MATCHED, 'the account stopped being matched');
  // The selected line's product went to LEVANT, raw — LEVANT names the plan.
  assert.deepEqual(t.worker[0].payload.plan, { productId: PRODUCT_100, productDescription: 'Roam - 100 GB' });

  // «مزامنة LEVANT» succeeded: LEVANT now records 100 GB; the action re-reads.
  record.stored.default = '100gb';
  record.lastSync = '2027-01-15T08:00:00Z';
  void t.ctl.reread('action');
  await t.c.advance(100);
  m = t.lastShow().model;
  assert.equal(planAlert(m), undefined, 'the warning outlived the sync');
  assert.equal(m.levantStatus, S.overlay_state_synced);
  assert.equal(m.tone, 'ok');
});

await check('a sync that was refused or failed leaves the warning standing', async () => {
  const t = setup({ lines: [onProduct(lineContent('SL-6230001-80', '4PBA068083778CT'), PRODUCT_UNL, 'Roam - Unlimited')] });
  levantRecording(t, { stored: { default: '100gb' } });
  void t.ctl.arrive();
  await t.c.advance(100);
  assert.ok(planAlert(t.lastShow().model));
  // The sync changed nothing in LEVANT: the re-read finds the same record.
  void t.ctl.reread('action');
  await t.c.advance(100);
  const m = t.lastShow().model;
  assert.ok(planAlert(m), 'the warning was dropped although LEVANT still disagrees');
  assert.equal(m.levantStatus, S.overlay_state_needs_sync);
});

await check('another account never inherits the previous account\'s warning', async () => {
  const other = 'ACC-1111111-22222-33';
  const t = setup({ lines: [onProduct(lineContent('SL-6230001-80', '4PBA068083778CT'), PRODUCT_100, 'Roam - 100 GB')] });
  levantRecording(t, { stored: { [ACC]: 'unlimited', [other]: 'unlimited' } });
  void t.ctl.arrive();
  await t.c.advance(100);
  assert.ok(planAlert(t.lastShow().model));
  const before = t.draws.length;
  t.page.href = 'https://starlink.com/account/home?accountNumber=' + other;
  t.w.lines = [onProduct(lineContent('SL-7777777-77', '4PBA077777777AA', { acc: other }), PRODUCT_UNL, 'Roam - Unlimited')];
  void t.ctl.arrive();
  await t.c.advance(100);
  const after = t.draws.slice(before);
  assert.equal(after[0].kind, 'loading');
  for (const d of after.filter((x) => x.kind === 'show')) {
    assert.equal(planAlert(d.model), undefined, 'the previous account\'s warning was drawn on the new one');
  }
  assert.equal(t.lastShow().model.levantStatus, S.overlay_state_synced);
});

await check('several lines: nothing is compared before a pick, and the pick\'s own product is the one compared', async () => {
  const unl = onProduct(lineContent('SL-1000001-11', '4PBA000000001AA'), PRODUCT_UNL, 'Roam - Unlimited');
  const hundred = onProduct(lineContent('SL-1000002-22', '4PBA000000002BB'), PRODUCT_100, 'Roam - 100 GB');
  const t = setup({ lines: [unl, hundred] });
  levantRecording(t, { stored: { default: 'unlimited' } });
  void t.ctl.arrive();
  await t.c.advance(100);
  let m = t.lastShow().model;
  assert.equal(t.worker.at(-1).payload.plan, null, 'a product was sent before any line was picked');
  assert.equal(planAlert(m), undefined);
  assert.notEqual(m.levantStatus, S.overlay_state_synced);
  void t.ctl.chooseLine('SL-1000002-22');
  await t.c.advance(100);
  m = t.lastShow().model;
  assert.deepEqual(t.worker.at(-1).payload.plan, { productId: PRODUCT_100, productDescription: 'Roam - 100 GB' });
  assert.ok(planAlert(m), 'the picked 100 GB line was not compared');
  void t.ctl.chooseLine('SL-1000001-11');
  await t.c.advance(100);
  m = t.lastShow().model;
  assert.equal(planAlert(m), undefined, 'the other line\'s comparison leaked');
  assert.equal(m.levantStatus, S.overlay_state_synced);
});

await check('a stale KIT in LEVANT: matched, warned, only the KIT listed; a sync that repairs it clears the warning on the re-read', async () => {
  const deviceAlert = (model) => model.alerts.find((a) => a.title === S.overlay_alert_device_mismatch);
  const t = setup({ lines: [onProduct(lineContent('SL-6230001-80', '4PBA068083778CT'), PRODUCT_UNL, 'Roam - Unlimited')] });
  const record = { stored: { default: 'unlimited' }, device: { kit: 'KIT000000001' } };
  levantRecording(t, record);
  void t.ctl.arrive();
  await t.c.advance(100);
  // The page's serial, KIT AND UT went to LEVANT — the selected terminal's own.
  const sent = t.worker.at(-1).payload.identity;
  assert.equal(sent.dishSerialNumber, '4PBA068083778CT');
  assert.equal(sent.kitNumber, 'KIT' + '4PBA068083778CT'.slice(-6));
  assert.equal(sent.userTerminalId, utIdOf('4PBA068083778CT'));
  let m = t.lastShow().model;
  assert.equal(m.state, M.STATE.MATCHED, 'a stale KIT unmatched the account');
  assert.equal(m.levantStatus, S.overlay_state_needs_sync);
  const alert = deviceAlert(m);
  assert.ok(alert, 'no device warning');
  assert.equal(alert.rows.length, 1, 'a field that agrees was listed');
  assert.equal(alert.footer, S.overlay_alert_device_mismatch_footer);

  // «مزامنة LEVANT» repaired the KIT; the action re-reads — no reload.
  record.device = {};
  void t.ctl.reread('action');
  await t.c.advance(100);
  m = t.lastShow().model;
  assert.equal(deviceAlert(m), undefined, 'the warning outlived the repair');
  assert.equal(m.levantStatus, S.overlay_state_synced);
  assert.ok(t.w.calls.every((u) => READ_URL.some((re) => re.test(u))), 'a request outside the reads');
  assert.deepEqual([...new Set(t.worker.map((x) => x.type))], ['opsAccountContext'], 'the comparison asked the worker for more than a read');
});

await check('the whole page read goes to LEVANT, and the chip is LEVANT\'s verdict — the status agreeing too', async () => {
  // The production case: Starlink Active, LEVANT stopped, plan and device
  // agreeing. The workspace once compared those two and drew «متزامن».
  const t = setup({ lines: [onProduct(lineContent('SL-6230001-80', '4PBA068083778CT'), PRODUCT_UNL, 'Roam - Unlimited')] });
  const record = { stored: { default: 'unlimited' } };
  levantRecording(t, record);
  const recorded = t.io.worker;
  let levantStatus = 'إيقاف مؤقت';
  t.io.worker = async (type, payload) => {
    const answer = await recorded(type, payload);
    const c = answer.account.details.convergence;
    if (c) {
      c.fields.service_status = { state: levantStatus === 'فعال' ? 'same' : 'different', reason: null, values_hidden: false, provider: 'فعال', levant: levantStatus };
      if (levantStatus !== 'فعال') c.state = 'mismatch';
    }
    answer.account.details.service_status = levantStatus;
    return answer;
  };
  void t.ctl.arrive();
  await t.c.advance(100);

  const sent = t.worker.at(-1).payload.snapshot;
  assert.ok(sent && sent.service_line && sent.service_line.subscription, 'the page read did not go to LEVANT');
  assert.equal(sent.service_line.service_line_id, 'SL-6230001-80');
  assert.equal(sent.service_line.subscription.product_id, PRODUCT_UNL);
  assert.deepEqual(sent.alias_evidence, t.worker.at(-1).payload.aliasEvidence);
  let m = t.lastShow().model;
  assert.equal(m.planSync, 'synced');
  assert.equal(m.deviceSync, 'synced');
  assert.equal(m.levantStatus, S.overlay_state_needs_sync, 'called synchronized with the status differing');
  assert.ok(m.alerts.some((a) => a.title === S.overlay_alert_fields_mismatch), 'the differing status was not shown');

  // «مزامنة LEVANT» wrote the status; the action re-reads, and only LEVANT's
  // fresh verdict turns the chip green.
  levantStatus = 'فعال';
  void t.ctl.reread('action');
  await t.c.advance(100);
  m = t.lastShow().model;
  assert.equal(m.levantStatus, S.overlay_state_synced);
  assert.ok(!m.alerts.some((a) => a.title === S.overlay_alert_fields_mismatch));
});

await check('a billing hold is the account\'s: every line of it says so, and another account never inherits it', async () => {
  const billing = (model) => model.alerts.find((a) => a.title === S.overlay_alert_billing_suspended);
  const other = 'ACC-1111111-22222-33';
  const t = setup({ lines: [lineContent('SL-6230001-80', '4PBA068083778CT')] });
  t.w.suspensions = { [ACC]: [1] };
  void t.ctl.arrive();
  await t.c.advance(100);
  assert.ok(billing(t.lastShow().model), 'the account\'s category 1 was not said');
  const before = t.draws.length;
  t.page.href = 'https://starlink.com/account/home?accountNumber=' + other;
  t.w.lines = [lineContent('SL-7777777-77', '4PBA077777777AA', { acc: other })];
  void t.ctl.arrive();
  await t.c.advance(100);
  for (const d of t.draws.slice(before).filter((x) => x.kind === 'show')) {
    assert.equal(billing(d.model), undefined, 'the previous account\'s billing hold was drawn on the new one');
  }
  assert.ok(t.w.calls.every((u) => READ_URL.some((re) => re.test(u))), 'a request outside the reads');
});

await check('opening the account compares and writes nothing', async () => {
  const t = setup({ lines: [onProduct(lineContent('SL-6230001-80', '4PBA068083778CT'), PRODUCT_100, 'Roam - 100 GB')] });
  levantRecording(t, { stored: { default: 'unlimited' } });
  void t.ctl.arrive();
  await t.c.advance(100);
  assert.ok(planAlert(t.lastShow().model));
  assert.ok(t.w.calls.every((u) => READ_URL.some((re) => re.test(u))), 'a request outside the reads');
  assert.deepEqual([...new Set(t.worker.map((x) => x.type))], ['opsAccountContext'], 'a mismatch asked the worker for more than a read');
});

// ---- «تحليل الاستهلاك» ----------------------------------------------------------

/** Billing cycles for 2027 (the fake clock reads 2027-01-15, so the review year is 2027). */
const cyclesOf = (gbs, { year = 2026 } = {}) => gbs.map((gb, i) => ({
  startDate: `${year}-${String(i + 1).padStart(2, '0')}-13T00:00:00+00:00`,
  endDate: i === 11 ? `${year + 1}-01-13T00:00:00+00:00` : `${year}-${String(i + 2).padStart(2, '0')}-13T00:00:00+00:00`,
  totalAmountGB: gb,
  dataUsageSummaryLines: [{ summaryLineType: 1, consumedAmountGB: gb }],
}));
const usageCalls = (t) => t.w.calls.filter((u) => u.includes('data-usage'));

await check('the analysis is the screen\'s own usage read: no second request on a normal read', async () => {
  const t = setup();
  t.w.usageHistory = { 'SL-6230001-80': cyclesOf([20, 30, 40, 50, 60, 70, 60, 50, 40, 30, 20, 10]) };
  void t.ctl.arrive();
  await t.c.advance(100);
  assert.equal(usageCalls(t).length, 1, 'the screen did not read usage once');
  // The fake clock reads January 2027: the window reviewed is 2026's.
  const result = await t.ctl.analyzeUsage();
  assert.equal(result.analysis.window.year, 2026);
  assert.equal(result.analysis.metrics.readings, 9, 'January–September 2026, completed');
  assert.equal(result.ok, true, JSON.stringify(result));
  assert.equal(usageCalls(t).length, 1, 'the analysis asked Starlink again');
  assert.equal(result.serviceLine, 'SL-6230001-80');
  assert.equal(result.account, ACC);
  assert.equal(usageCalls(t)[0], `/api/telemetryagg/v1/data-usage/account/${ACC}/service-line/SL-6230001-80/annotated`);
  // Every request the whole thing made was one of the reads; none writes.
  assert.ok(t.w.calls.every((u) => READ_URL.some((re) => re.test(u))), 'a request outside the reads');
  // The details tab draws the same answer without reading again.
  t.ctl.openDetails('usage');
  await t.c.advance(0);
  const drawn = t.details[t.details.length - 1];
  assert.equal(drawn.tab, 'usage');
  assert.equal(drawn.model.state, 'analysis');
  assert.equal(usageCalls(t).length, 1, 'the details tab read usage again');
});

await check('the analysis reads the selected line, and only once a line is picked', async () => {
  const one = lineContent('SL-1000001-11', '4PBA000000001AA');
  const two = lineContent('SL-1000002-22', 'M1HT00000002');
  const t = setup({ lines: [one, two] });
  t.w.usageHistory = { 'SL-1000001-11': cyclesOf([500, 500, 500]), 'SL-1000002-22': cyclesOf([10, 10, 10]) };
  void t.ctl.arrive();
  await t.c.advance(100);
  assert.deepEqual(await t.ctl.analyzeUsage(), { ok: false, reason: 'no_line' }, 'a line nobody picked was analysed');
  assert.equal(usageCalls(t).length, 0);

  void t.ctl.chooseLine('SL-1000002-22');
  await t.c.advance(100);
  const result = await t.ctl.analyzeUsage();
  assert.equal(result.serviceLine, 'SL-1000002-22');
  assert.deepEqual(usageCalls(t), [`/api/telemetryagg/v1/data-usage/account/${ACC}/service-line/SL-1000002-22/annotated`]);
});

await check('a line switched while the analysis runs drops its answer', async () => {
  const one = lineContent('SL-1000001-11', '4PBA000000001AA');
  const two = lineContent('SL-1000002-22', 'M1HT00000002');
  const t = setup({ lines: [one, two] });
  t.w.usageHistory = { 'SL-1000001-11': cyclesOf([500, 500, 500]), 'SL-1000002-22': cyclesOf([10, 10, 10]) };
  void t.ctl.arrive();
  await t.c.advance(100);
  // Line 1's usage answer is still on its way when the analysis starts…
  let release;
  t.w.holdUsage = new Promise((r) => { release = r; });
  void t.ctl.chooseLine('SL-1000001-11');
  await t.c.advance(100);
  const pending = t.ctl.analyzeUsage();
  // …and the employee picks line 2 before it lands.
  void t.ctl.chooseLine('SL-1000002-22');
  t.w.holdUsage = null;
  release();
  await t.c.advance(100);
  assert.deepEqual(await pending, { ok: false, reason: 'stale' }, 'an answer for the old line survived the switch');
  const fresh = await t.ctl.analyzeUsage();
  assert.equal(fresh.serviceLine, 'SL-1000002-22');
  assert.equal(fresh.analysis.metrics.windowMaxGB, 10, 'line 2 was analysed with line 1\'s cycles');
});

await check('a read whose usage failed is not asked again by the analysis', async () => {
  const t = setup();
  t.w.usageFails = true;
  void t.ctl.arrive();
  await t.c.advance(100);
  const n = usageCalls(t).length;
  assert.deepEqual(await t.ctl.analyzeUsage(), { ok: false, reason: 'read_failed' });
  assert.equal(usageCalls(t).length, n, 'the analysis retried a failed read');
  t.ctl.openDetails('usage');
  await t.c.advance(0);
  assert.equal(t.details[t.details.length - 1].model.state, 'failed');
});

await check('before the read names its account, the analysis is "not ready", never "no line"', async () => {
  const t = setup();
  let release;
  t.w.hold = new Promise((r) => { release = r; });
  void t.ctl.arrive();
  assert.deepEqual(await t.ctl.analyzeUsage(), { ok: false, reason: 'not_ready' });
  release();
  await t.c.advance(100);
});

// Fixed offer identity comes from the exact server match, never its base SKU.
const fixedResolution = (overrides = {}) => M.resolution({
  ok: true,
  providerPlan: { commercialPlanId: 71, commercialPlanName: 'Base parent', package: '100gb', productId: 'base-sku' },
  account: { account_number: '271', details: {
    plan: { commercial_plan_id: 71, commercial_plan_name: 'Fixed 500 GB', source: 'commercial_plan' },
    convergence: { state: 'synced', fields: {} },
    fixed_plan_match: { state: 'matched', comparison: 'same', commercial_plan_id: 71, commercial_plan_name: 'Fixed 500 GB', mode: 'shadow', ...overrides },
  } },
});

await check('fixed exact match controls comparison, including same base SKU with different block counts', () => {
  assert.equal(M.planComparison(fixedResolution()).state, 'synced');
  const different = fixedResolution({ comparison: 'different', commercial_plan_id: 72, commercial_plan_name: 'Fixed 1000 GB' });
  assert.equal(M.planComparison(different).state, 'mismatch');
  assert.equal(M.planComparison(different).live, 72);
  assert.equal(M.syncSummary(different).state, 'review', 'shadow comparison must not promise a sync repair');
  assert.equal(M.syncSummary(fixedResolution({ comparison: 'different', commercial_plan_id: 72, mode: 'live' })).state, 'review', 'live mode alone does not prove binding ownership/price eligibility');
  assert.equal(M.syncSummary(fixedResolution({ comparison: 'different', commercial_plan_id: 72, mode: 'off' })).state, 'review');
});

await check('unknown, unmatched, ambiguous and held fixed identities never fall back to matching base SKU', () => {
  for (const state of ['unknown', 'unmatched', 'ambiguous', 'held']) {
    const res = fixedResolution({ state, comparison: 'same' });
    assert.equal(M.planComparison(res).state, 'unknown', state);
    assert.equal(M.planComparison(res).live, null, state);
    assert.equal(M.syncSummary(res).state, state === 'held' ? 'review' : 'unknown', state);
    assert.equal(res.providerPlan.commercialPlanId, 71, 'presentation must not rewrite provider eligibility');
    assert.equal(M.blocksWrites(res), false, 'existing account eligibility is unchanged');
  }
});

await check('present null match fails closed but legacy omitted match retains comparison', () => {
  const res = fixedResolution();
  res.account.details.fixed_plan_match = null;
  assert.equal(M.planComparison(res).state, 'unknown');
  delete res.account.details.fixed_plan_match;
  assert.equal(M.planComparison(res).state, 'synced');
});

await check('hidden plan details do not expose fixed identity or alter role-hidden rendering', () => {
  const res = fixedResolution();
  res.account.details = null;
  assert.equal(M.planComparison(res), null);
  assert.equal(M.syncSummary(res), null);
});

await check('fixed display separates observed identity and stored offer, and explains shadow holds', async () => {
  const t = setup({ lines: [onProduct(lineContent('SL-6230001-80', '4PBA068083778CT'), PRODUCT_100, 'Observed terminal access')] });
  let state = 'unknown';
  t.io.worker = async () => {
    const res = fixedResolution({ state, commercial_plan_name: state === 'matched' ? 'Fixed 1000 GB' : null,
      commercial_plan_id: state === 'matched' ? 72 : null, comparison: state === 'matched' ? 'different' : 'unknown' });
    res.account.details.plan.source = 'package_snapshot';
    return { ok: true, account: res.account, providerPlan: res.providerPlan };
  };
  void t.ctl.arrive();
  await t.c.advance(100);
  let m = t.lastShow().model;
  const field = (rows, key) => rows.find((r) => r.label === S[key])?.value.text;
  assert.equal(field(m.levant, 'overlay_field_stored_plan'), 'Fixed 500 GB');
  assert.equal(field(m.provider, 'overlay_field_plan'), 'Observed terminal access');
  assert.ok(field(m.levant, 'overlay_field_fixed_plan_binding').includes(S.overlay_fixed_plan_unknown));
  assert.ok(field(m.levant, 'overlay_field_fixed_plan_binding').includes(S.overlay_fixed_plan_mode_shadow));
  assert.notEqual(m.levantStatus, S.overlay_state_synced);
  assert.ok(!JSON.stringify(m).includes('Base parent'));
  state = 'matched';
  void t.ctl.reread('action');
  await t.c.advance(100);
  m = t.lastShow().model;
  assert.ok(field(m.provider, 'overlay_field_plan').includes('Fixed 1000 GB'));
  assert.equal(field(m.levant, 'overlay_field_stored_plan'), 'Fixed 500 GB');
  assert.equal(planAlert(m).text, S.overlay_fixed_plan_mismatch_review);
});

if (failures.length > 0) {
  console.error(`\n${failures.length} workspace case(s) failed`);
  process.exit(1);
}
console.log(`\n${passed} cases passed`);
