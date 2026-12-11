/*
 * LEVANT's full screen, the menu and the keyboard shortcuts, in a real Chromium.
 *
 * The extension's own content scripts — read from the manifest, in its order —
 * run on a stand-in Starlink page whose API answers come from fixtures here
 * (shaped like the live responses observed on 2026-10-02), with `chrome.*`
 * stubbed so the "worker" is this file. Nothing is mocked inside the
 * extension: the registry, the menu, the dispatcher, the line bootstrap and the
 * shell are the shipped code.
 *
 * Pinned here: LEVANT is the screen on the account page — full viewport,
 * expanded by default, minimized to one button and back, open again whenever
 * the employee arrives; Home alone fills it, from Starlink's own service-line
 * list, with GETs only, and never a Subscriptions visit; several lines are
 * offered and none assumed; a read still running never reads as a failure; an
 * account switch shows nothing of the previous account; one host and one key
 * handler; a press from any surface runs once; nothing fires while typing; the
 * pause asks before it writes, and its dialog sits ABOVE LEVANT; an account
 * LEVANT does not know cannot be written to; LEVANT being down leaves Starlink
 * usable; an orphaned script and a page script start nothing.
 *
 * Called by `UnifiedExtensionPackageTest`. Prints SKIPPED and exits 0 when no
 * Chromium is installed for Playwright; any failure exits non-zero.
 *
 * argv: <path to the extension directory>
 */

import { strict as assert } from 'node:assert';
import { readFileSync } from 'node:fs';
import path from 'node:path';
import { pathToFileURL } from 'node:url';
import { randomUUID } from 'node:crypto';

let chromium;
try {
  ({ chromium } = await import('playwright'));
} catch {
  console.log('SKIPPED: playwright is not installed');
  process.exit(0);
}

const dir = process.argv[2];
const manifest = JSON.parse(readFileSync(path.join(dir, 'manifest.json'), 'utf8'));
// Every content script that runs on an account page, in the manifest's order.
const SCRIPTS = manifest.content_scripts
  .filter((entry) => entry.matches.some((m) => m.includes('starlink.com/account/') || m === 'https://starlink.com/*'))
  .flatMap((entry) => entry.js);
// …and their stylesheets, as Chrome injects them: the dialogs' layer is there.
const STYLES = manifest.content_scripts
  .filter((entry) => entry.matches.some((m) => m.includes('starlink.com/account/') || m === 'https://starlink.com/*'))
  .flatMap((entry) => entry.css || []);
await import(pathToFileURL(path.resolve(dir, 'strings.js')).href);
const S = globalThis.EXT_STRINGS;
// The worker's own automatic-sync queue, for the cases that follow an operation to its sync.
const { createAutoSyncQueue } = await import(pathToFileURL(path.resolve(dir, 'auto-sync-queue.js')).href);

let browser;
try {
  browser = await chromium.launch();
} catch (e) {
  console.log('SKIPPED: no Chromium for Playwright (' + String(e.message).split('\n')[0] + ')');
  process.exit(0);
}

const ACC = 'ACC-8550001-11111-12';
const ACC2 = 'ACC-8550002-22222-23';
const ACC3 = 'ACC-8550003-33333-34';
const SL = 'SL-6230001-80';
const SL2 = 'SL-6230002-81';
const SL3A = 'SL-6230003-82';
const SL3B = 'SL-6230004-83';
// Starlink's Home names no line and no account in its address.
const HOME = 'https://starlink.com/account/home';
const HOME2 = 'https://starlink.com/account/home?switched=2';

const SERIALS = { [SL]: '4PBA068083778CT', [SL2]: '4PBA000000222BB', [SL3A]: 'M1HT00000003AA', [SL3B]: 'M1HT00000004BB' };
const UT_IDS = { [SL]: '40208f0a-c900191c-18e76629', [SL2]: '40208f0a-c900191c-00000002', [SL3A]: '40208f0a-c900191c-0000003a', [SL3B]: '40208f0a-c900191c-0000003b' };
const LINES = { [ACC]: [SL], [ACC2]: [SL2], [ACC3]: [SL3A, SL3B], ACC_NONE: [] };
const accountOf = (sl) => Object.keys(LINES).find((acc) => LINES[acc].includes(sl));

/** `product` replaces the line's plan when a case sets one (`w.product`). */
const lineDoc = (sl, product = null, flags = null) => ({
  serviceLineNumber: sl,
  accountReferenceId: accountOf(sl),
  userTerminals: [{
    dishSerialNumber: SERIALS[sl], serialNumber: 'KIT' + SERIALS[sl].slice(-6), userTerminalId: UT_IDS[sl], active: true,
    lastConnected: '2025-08-20T18:09:05Z', routers: [{ routerId: '0100000000000000010D2A00', lastConnected: '2025-08-19T18:21:40Z' }],
  }],
  subscription: {
    productId: 'cy-consumer-subscription', productDescription: sl === SL3B ? 'Roam - 100 GB' : 'Roam - Unlimited',
    ...(product || {}),
    active: true, isSuspended: false, isPaused: false, isStandby: false, isStandbyPending: false, canChangeService: true,
    subscriptionReferenceId: 'ref-' + sl,
    endDate: null, canResumeService: false, pendingActivation: false, dataPoolId: null, delayedDataPoolId: null, delayedProductId: null,
    // A case's line state (Standby, suspended…) over the healthy default.
    ...(flags || {}),
  },
});

const SYNC_RESULT = {
  outcome: 'exact_match', success: true, mode: 'live', applied: true, replayed: false,
  provider_account_number: '271', account: { account_number: '271' }, changed_fields: [], changes: [],
  warnings: [], task: 'none', conflict: null, next_action: 'none',
};

const matched = (number) => ({
  ok: true,
  account: { account_number: number, details: { account_name: 'LEVANT ' + number, service_status: 'فعال', package: 'unlimited', payment_due_date: '2026-10-13', last_synced_at: null, financial: null } },
});

/** One scenario's world: what Starlink and the worker answer, and what was asked. */
function world() {
  return {
    requests: [],
    messages: [],
    storage: {},
    // Starlink's own selected account: its session, not anything LEVANT sends.
    selected: ACC,
    levant: () => matched('271'),
    delay: {},
    apiDelay: {},
    // A request Starlink never answers: `stall(method, url)` true holds it
    // unanswered for good (0.13.1 — the reads and the sign-out must end).
    stall: null,
    throwFor: new Set(),
    // Starlink's session: before this instant the list and the login answer
    // as a half-built session does (`notReady`: 401, or a login page).
    sessionReadyAt: 0,
    notReady: 401,
    listStatus: null,
    outOfPriority: false,
    product: null,
    telemetryBodies: [],
    lastBody: null,
    suspensions: [],
    balanceDue: 0,
    lineFlags: null,
    options: null,
    obligations: [],
    // 0.14.0 — the selected line's travel/roam restriction (null = none) and
    // the dish's active-alert codes (null = none), for the diagnostic alerts.
    roam: null,
    dishAlerts: null,
    dishReportedAt: null,
    dataSharing: 200,
    // The billing reservation's answer, LEVANT's answer to a report send, and
    // to the commit of a billing record an earlier run left pending.
    reserve: null,
    contacts: null,
    contactRefusal: null,
    reportAnswer: null,
    commit: null,
    // «تغيير الباقة»: the plan updates Starlink received, and what a live sync wrote.
    updates: [],
    autoSync: null,
    onSync: null,
    // LEVANT's execution claim (0.10.5): granted unless a refusal is set.
    claims: [],
    results: [],
    claimRefusal: null,
    api(method, url) {
      const p = url.split('?')[0];
      const sessionRead = p === '/api/auth-rp/auth/user' || p === '/api/auth/auth/user' || p === '/api/webagg/v2/accounts/service-lines';
      if (method === 'GET' && sessionRead && Date.now() < this.sessionReadyAt) {
        return this.notReady === 'html'
          ? { status: 200, contentType: 'text/html', raw: '<!doctype html><title>Sign in</title>' }
          : { status: this.notReady, body: {} };
      }
      if (method === 'GET' && (p === '/api/auth-rp/auth/user' || p === '/api/auth/auth/user')) return { body: { email: 'ahmadsyria271@shamstar.site' } };
      if (method === 'GET' && p === '/api/webagg/v2/accounts/service-lines' && this.listStatus) return { status: this.listStatus, body: {} };
      if (method === 'GET' && p === '/api/webagg/v2/accounts/service-lines') {
        const results = LINES[this.selected].map((sl) => lineDoc(sl, this.product, this.lineFlags));
        return { body: { content: { totalCount: results.length, pageIndex: 0, limit: 10, isLastPage: true, results } } };
      }
      const single = /^\/api\/webagg\/v2\/accounts\/service-line\/(SL-[0-9-]+)$/.exec(p);
      if (method === 'GET' && single && SERIALS[single[1]]) return { body: { content: lineDoc(single[1], this.product, this.lineFlags) } };
      if (method === 'GET' && p === '/api/accounts/v3/accounts/contact') {
        return { body: { content: [{ accountNumber: this.selected, accountName: 'CUSTOMER ' + this.selected.slice(-2), billingDayOfMonth: 13, nextDueDate: '2026-10-13T00:00:00' }] } };
      }
      // A real contact carries its role numbers; this one already holds
      // Billing and Technical (0.23.0 checks them on every billing action).
      // Paged like Starlink: page 0 holds the one contact, page 1 is empty.
      // A case that sets `contacts` gets a list Starlink's writes change
      // (2026-11-20, the billing flow): POST adds Billing-only, PUT …/access
      // sets the roles, DELETE removes — unless `contactRefusal` names the
      // write Starlink refuses with its MFA answer.
      if (this.contacts) {
        const id = /^\/api\/webagg\/v3\/accounts\/contacts\/([\w-]+)(\/access)?$/.exec(p);
        const mfa = { status: 412, body: { isValid: false, errors: [{ errorCode: 'MFA_PROTECTED_ENDPOINT' }] } };
        if (method === 'GET' && p === '/api/webagg/v3/accounts/contacts') {
          const page = Number(new URLSearchParams(url.split('?')[1] || '').get('page') || 0);
          return { body: { content: { results: page === 0 ? structuredClone(this.contacts) : [], isLastPage: true, totalCount: this.contacts.length } } };
        }
        if (method === 'POST' && p === '/api/webagg/v3/accounts/contacts') {
          if (this.contactRefusal === 'POST') return mfa;
          const sent = JSON.parse(this.lastBody);
          this.contacts.push({ subjectId: 'new-' + this.contacts.length, email: sent.email, roles: sent.roles, customRoles: [] });
          return { body: { isValid: true, errors: [] } };
        }
        if (method === 'PUT' && id && id[2]) {
          if (this.contactRefusal === 'PUT') return mfa;
          const c = this.contacts.find((x) => x.subjectId === id[1]);
          c.roles = JSON.parse(this.lastBody).roles;
          return { body: { isValid: true, errors: [] } };
        }
        if (method === 'DELETE' && id && !id[2]) {
          if (this.contactRefusal === 'DELETE') return mfa;
          this.contacts = this.contacts.filter((x) => x.subjectId !== id[1]);
          return { body: { isValid: true, errors: [] } };
        }
      }
      if (method === 'GET' && p === '/api/webagg/v3/accounts/contacts') {
        const page = Number(new URLSearchParams(url.split('?')[1] || '').get('page') || 0);
        return { body: { content: { results: page === 0 ? [{ subjectId: 'c13', email: 'bg-13@shamstar.site', roles: [1004, 1002], customRoles: [] }] : [] } } };
      }
      if (method === 'GET' && p === '/api/webagg/v1/public/subscriptions/query') return { body: { content: { customerAccountId: this.selected, previousDueDate: '2026-09-13T00:00:00', nextDueDate: '2026-10-13T00:00:00', billingDayOfMonth: 13 } } };
      if (method === 'GET' && p === '/api/webagg/v1/public/billing/payable-balances') return { body: { content: { balances: [{ dueAmount: this.balanceDue, isoCurrencyCode: 'EUR' }] } } };
      if (method === 'GET' && /^\/api\/webagg\/v1\/demand-surcharge\/SL-[0-9-]+$/.test(p)) return { body: { content: { price: { value: 0, currencyCode: { isoString: 'USD' } } }, errors: [], isValid: true } };
      if (method === 'GET' && p === '/api/webagg/v1/payment-method') return { body: { content: { type: 'CreditCard' } } };
      if (method === 'GET' && p === '/api/webagg/v1/payment-method/default') return { body: { content: { cardType: 'Visa', last4: '4242', cardholderName: 'CARD HOLDER' } } };
      if (method === 'GET' && p === '/api/accounts/v1/accounts/customer-details/obligations') return { body: { content: this.obligations } };
      if (method === 'GET' && p === '/api/webagg/v1/public/outages') return { body: { content: null } };
      if (method === 'GET' && /^\/api\/accounts\/v1\/accounts\/ACC-[\w-]+\/active-suspension-categories$/.test(p)) return { body: { content: { activeSuspensionCategories: this.suspensions } } };
      if (method === 'GET' && /^\/api\/accounts\/v1\/public\/roam-restriction\/SL-[\w-]+$/.test(p)) return { body: { content: this.roam } };
      if (method === 'GET' && p === '/api/accounts/v2/accounts') return { body: { content: { accountNumber: this.selected, billingDayOfMonth: 13, dataSharingPreference: this.dataSharing } } };
      if (method === 'GET' && /\/data-usage\/account\/ACC-[\w-]+\/service-line\/SL-[\w-]+\/annotated$/.test(p) && this.usageHistory) {
        return { body: { content: { servicePlan: { usageLimitGB: 0 }, billingCyclesAnnotated: this.usageHistory } } };
      }
      if (method === 'GET' && /\/data-usage\/account\/ACC-[\w-]+\/service-line\/SL-[\w-]+\/annotated$/.test(p)) {
        const day = 86400000;
        const cycle = { startDate: new Date(Date.now() - 10 * day).toISOString(), endDate: new Date(Date.now() + 20 * day).toISOString() };
        // The live Roam 100 GB line that ran out (2026-10-03).
        if (this.outOfPriority) {
          return { body: { content: {
            overageProductSummaryLine: null,
            servicePlan: { productId: 'cy-consumer-subscription-roam-100-0526', usageLimitGB: 100 },
            billingCyclesAnnotated: [Object.assign({ totalAmountGB: 110.72, dataUsageSummaryLines: [{ summaryLineType: 1, dataBucketIndex: 2, consumedAmountGB: 10.72 }, { summaryLineType: 6, dataBucketIndex: 0, consumedAmountGB: 100 }] }, cycle)],
          } } };
        }
        return { body: { content: {
          overageProductSummaryLine: { name: 'Ocean Mode', summaryLineType: 2, consumedAmountGB: 0, usageLimitGB: 0, isOptedIntoOverage: false, pricePerGB: 1.91, isoCurrencyCode: 'EUR' },
          billingCyclesAnnotated: [Object.assign({ totalAmountGB: 42.5, dataUsageSummaryLines: [{ summaryLineType: 1, usageLimitGB: 0, consumedAmountGB: 42.5 }] }, cycle)],
        } } };
      }
      if (method === 'POST' && p === '/api/device-data/cache/v1/telemetry/external') {
        this.telemetryBodies.push(this.lastBody);
        const ids = JSON.parse(this.lastBody).filters[0].value;
        const dishAlerts = this.dishAlerts || (this.outOfPriority ? [97] : []);
        return { body: {
          data: {
            values: ids.map((id) => (id.startsWith('ut') ? ['u', (this.dishReportedAt || Date.now()) * 1e6, id, 55232, dishAlerts] : ['r', Date.now() * 1e6, id, 90061, 10, []])),
            columnNamesByDeviceType: { u: ['DeviceType', 'UtcTimestampNs', 'DeviceId', 'Uptime', 'ActiveAlerts'], r: ['DeviceType', 'UtcTimestampNs', 'DeviceId', 'WifiUptimeS', 'Clients', 'ActiveAlerts'] },
          },
          metadata: { enums: { AlertsByDeviceType: { u: { 55: 'disabled_no_active_service_line', 95: 'disabled_account_disabled', 97: 'data_overage_rate_limited' }, r: {} } } },
        } };
      }
      if (method === 'GET' && p === '/api/auth/v1/current-user') return { body: { content: { name: 'PROFILE NAME', email: 'profile@example.com', phoneNumber: '+10000' } } };
      if (method === 'GET' && /^\/api\/webagg\/v1\/public\/payments\/account\/ACC-[\w-]+$/.test(p)) return { body: { content: { results: [{ paymentDate: '2026-09-13T08:00:00', amount: 95, isoCurrencyCode: 'EUR', status: 'Captured', failed: false, customerFullName: 'CUSTOMER FULL NAME', customerEmail: 'customer@example.com', paymentMethod: 'Visa 4242' }] } } };
      if (method === 'DELETE' && p.startsWith('/api/webagg/v2/accounts/cancel-service/')) return { body: { isValid: true, content: '2026-10-13T00:00:00Z' } };
      // Change options as the 2026-10-03 capture had them: the open package
      // «from now» or from the next cycle, 100 GB, and Residential beside them.
      const options = /^\/api\/webagg\/v1\/public\/subscriptions\/change-options\/(SL-[0-9-]+)$/.exec(p);
      if (method === 'GET' && options && this.options) return { body: { content: this.options() } };
      if (method === 'GET' && options) {
        const current = (this.product && this.product.productId) || 'cy-consumer-subscription';
        const offer = (productId, name, monthly, now) => ({ productResponse: { productId, name, isStandby: false }, variants: [
          { effectiveTimestamp: '2026-10-13T00:00:00+00:00', immediateCharges: [], recurringCharges: [{ amount: monthly, isoCurrencyCode: 'EUR', transactionType: 0, effectiveTimestamp: '2026-10-13T00:00:00+00:00' }], oneTimeAmount: 0, recurringAmount: monthly, dataBlocks: [] },
          { effectiveTimestamp: null, immediateCharges: [{ amount: now, isoCurrencyCode: 'EUR', transactionType: 0 }], recurringCharges: [{ amount: monthly, isoCurrencyCode: 'EUR', transactionType: 0, effectiveTimestamp: '2026-10-13T00:00:00+00:00' }], oneTimeAmount: now, recurringAmount: monthly, dataBlocks: [] },
        ] });
        const all = [
          offer(PLAN_UNLIMITED, 'Roam Unlimited', 95, 21.6),
          offer(PLAN_100, 'Roam 100GB', 45, 0),
          offer('cy-consumer-subscription-residential', 'Residential', 75, 10),
        ].filter((o) => o.productResponse.productId !== current);
        return { body: { content: { currentProduct: { productId: current, isoCurrencyCode: 'EUR', isStandby: false }, pendingProduct: null, changeOptions: all } } };
      }
      const update = /^\/api\/webagg\/v1\/public\/subscriptions\/line\/([\w-]+)\/product\/([\w-]+)\/update$/.exec(p);
      if (method === 'POST' && update) {
        this.updates.push({ url, body: this.lastBody });
        // Starlink applies it: the line is on the new product from now on —
        // out of Standby, if it was in it.
        this.product = { productId: update[2], productDescription: update[2] === PLAN_UNLIMITED ? 'Roam - Unlimited' : 'Roam - 100 GB' };
        this.lineFlags = null;
        this.options = null;
        return { body: { errors: [], warnings: [], information: [], isValid: true } };
      }
      return null;
    },
    async worker(message) {
      this.messages.push(message);
      if (this.throwFor.has(message.type)) throw new Error('worker asleep');
      // The answer is decided when the question is asked, like a server
      // would; only its arrival is late.
      const levant = message.type === 'opsAccountContext' ? this.levant(message) : null;
      const delay = typeof this.delay[message.type] === 'function' ? this.delay[message.type](message) : this.delay[message.type];
      if (delay) await new Promise((r) => setTimeout(r, delay));
      switch (message.type) {
        case 'opsCapabilities': return { ok: true, operations: true, eligible: true, providerSync: { mode: 'live', snapshotVersion: 1 }, fullTelegram: true };
        case 'opsAccountContext': return levant;
        case 'opsPlanChangeClaim':
          this.claims.push(message);
          return this.claimRefusal || { ok: true, execution: { id: 'e0e0e0e0-0000-4000-8000-0000000000aa', correlationId: 'c0ffee00-0000-4000-8000-0000000000bb', state: 'claimed' } };
        case 'opsPlanChangeResult':
          this.results.push(message);
          return { ok: true, state: message.outcome };
        // The owner's case: LEVANT and Starlink already agree on the mailbox.
        case 'opsReserveBilling': return this.reserve || { ok: true, outcome: 'already_assigned', billingEmail: 'bg-13@shamstar.site', billingAccount: 'bg.13', reservationId: 'res-1', expiresAt: new Date(Date.now() + 600000).toISOString() };
        case 'opsSendReport': return this.reportAnswer || { ok: true };
        case 'opsCommitBilling': return this.commit || { ok: false, error: 'unexpected', message: 'x' };
        case 'opsReleaseBilling': return { ok: true };
        case 'opsVerifyBillingAllocation': return { ok: true, verified: true, reservation_state: message.reservationId ? 'active' : null };
        case 'opsProviderSync':
          if (this.onSync) { const answer = this.onSync(message); if (answer) return answer; }
          return { ok: true, result: SYNC_RESULT };
        case 'opsAutoSync': return { ok: true, answer: this.autoSync ? await autoSyncAnswer(this.autoSync, message) : null };
        case 'opsReportEvent': return { ok: true, queued: false };
        case 'getDetectedEmail': return { email: null };
        default: return { ok: false, error: 'unexpected', message: 'x' };
      }
    },
    count(type) { return this.messages.filter((m) => m.type === type).length; },
    // The telemetry CACHE query is a read sent as a POST; every other non-GET is a write.
    writes() { return this.requests.filter((r) => r.method !== 'GET' && r.url !== '/api/device-data/cache/v1/telemetry/external'); },
    queries() { return this.requests.filter((r) => r.method === 'POST' && r.url === '/api/device-data/cache/v1/telemetry/external'); },
    reads(prefix) { return this.requests.filter((r) => r.method === 'GET' && r.url.startsWith(prefix)).length; },
  };
}

const PLAN_100 = 'cy-consumer-subscription-roam-100-0526';
const PLAN_UNLIMITED = 'cy-consumer-subscription-mini-mobile-regional-increased-0526';
const PLAN_PACKAGE = { [PLAN_100]: '100gb', [PLAN_UNLIMITED]: 'unlimited' };
/**
 * The server's answer for one product (0.10.8): the package and how it knows
 * it. Every product these fakes name is an id the server's map holds.
 */
const serverPlan = (pkg) => ({ package: pkg || null, source: pkg ? 'known_product_id' : 'unknown' });

/** The worker's queue, answering the page as handleOpsAutoSync does. */
function workerQueue() {
  const store = {};
  return createAutoSyncQueue({
    storage: { get: async (key) => ({ [key]: store[key] }), set: async (items) => { Object.assign(store, items); } },
    now: () => Date.now(),
    token: () => randomUUID(),
    pairing: async () => 'pairing-1',
  });
}
async function autoSyncAnswer(queue, { action, request, serviceLineId, token, verdict }) {
  if (action === 'enqueue') return queue.enqueue(request);
  if (action === 'claim') return queue.claim({ serviceLineId: serviceLineId || null });
  if (action === 'report') return queue.report({ serviceLineId, token, verdict });
  if (action === 'settle') return queue.settle({ serviceLineId });
  if (action === 'nextDue') return { nextDue: await queue.nextDue() };
  return null;
}

/**
 * LEVANT with an approved «تغيير الباقة» on account 271: `w.stored` is the plan
 * LEVANT recorded (a live sync rewrites it), `w.request` the open request.
 */
const withPlanRequest = (w) => (message) => ({
  ok: true,
  account: { account_number: '271', details: {
    account_name: 'LEVANT 271', service_status: 'فعال', payment_due_date: '2026-10-13', last_synced_at: '2026-10-03T19:11:00Z',
    plan: { package: w.stored, source: 'financial_value' },
    financial: { status: 'مدفوع', value_amount: w.stored === 'unlimited' ? '130.00' : '65.00', mailbox: 'bg.13' },
    // The revision a claim names, how LEVANT holds the request (0.10.5), and
    // whether automated execution is on (0.19.0; default on here — a test may
    // override to false to draw the complete-by-hand state).
    open_plan_change: w.request ? { revision: 0, execution: null, automated_execution_enabled: true, ...w.request } : null,
    // LEVANT's stored device is the page's (0.10.6): only the plan is in question here.
    device_comparison: sameDevice(message.identity),
    convergence: planVerdict(message, message.plan ? PLAN_PACKAGE[message.plan.productId] : null, w.stored),
  } },
  // The server echoes the product it named (0.10.7): the plan change binds to it.
  providerPlan: message.plan ? { productId: message.plan.productId, ...serverPlan(PLAN_PACKAGE[message.plan.productId]) } : null,
  // LEVANT names every offered product (0.10.7): the one package authority.
  ...(message.offered ? { offeredPlans: Object.fromEntries(message.offered.map((o) => [o.productId, serverPlan(PLAN_PACKAGE[o.productId])])) } : {}),
});

/**
 * LEVANT's verdict (`details.convergence`, 0.10.10) — given only when the page
 * sent the snapshot it read, as the server needs it to judge. The chip shows
 * this and nothing it computes itself.
 */
const verdictIf = (message, state, fields = {}) => (message.snapshot && message.snapshot.service_line ? { state, reason: null, fields } : undefined);
const sameField = (value) => ({ state: 'same', reason: null, values_hidden: false, provider: value, levant: value });
/** The plan as the only field in question: LEVANT's two packages, compared. */
const planVerdict = (message, live, stored) => verdictIf(message, !live || !stored ? 'unknown' : live === stored ? 'synced' : 'mismatch',
  { plan: { state: !live || !stored ? 'unknown' : live === stored ? 'same' : 'different', reason: null, values_hidden: false, provider: live, levant: stored } });

/** LEVANT storing exactly the serial, KIT and UT the page reported. */
const sameDevice = (identity) => {
  const live = identity ? { serial: identity.dishSerialNumber, kit: identity.kitNumber, ut: identity.userTerminalId } : {};
  const fields = {};
  for (const key of ['serial', 'kit', 'ut']) {
    const value = live[key] || null;
    fields[key] = { state: value === null ? 'unknown' : 'same', provider: value, stored: value };
  }
  return { physical_match: true, fields };
};

const STUB = () => {
  window.__shadowModes = [];
  const attach = Element.prototype.attachShadow;
  // Test-only: a closed root is opened so the harness can look inside it; the
  // mode the extension ASKED for is kept and asserted.
  Element.prototype.attachShadow = function (init) {
    window.__shadowModes.push(init && init.mode);
    return attach.call(this, Object.assign({}, init, { mode: 'open' }));
  };
  const listeners = [];
  window.chrome = {
    runtime: {
      id: 'levant-test',
      getURL: (p) => location.origin + '/__ext/' + p,
      getManifest: () => ({ version: '0.9.0' }),
      sendMessage: (message) => window.__levantWorker(message),
      // The real worker lock is separately integration-tested by
      // ops-billing-recovery.mjs; this page fixture has one caller.
      connect: () => {
        const disconnected = [];
        return { onMessage: { addListener: fn => queueMicrotask(() => fn({ granted: true })) },
          onDisconnect: { addListener: fn => disconnected.push(fn) }, postMessage: () => {},
          disconnect: () => disconnected.forEach(fn => fn()) };
      },
    },
    storage: {
      local: {
        get: (keys) => window.__levantStorageGet(keys),
        set: async (items) => {
          await window.__levantStorageSet(items);
          const changes = {};
          for (const [k, v] of Object.entries(items)) changes[k] = { newValue: v };
          for (const l of listeners) l(changes, 'local');
        },
        // Like Chrome's: the billing flow (2026-11-20) clears its guard and
        // reads every key to settle older builds' journals.
        remove: (keys) => window.__levantStorageRemove(keys),
      },
      session: { get: async () => ({}), set: async () => {} },
      onChanged: { addListener: (fn) => listeners.push(fn) },
    },
  };
};

const PAGE = '<!doctype html><html><body><main id="starlink-app"><h1>Starlink</h1><input id="page-input" aria-label="x"></main></body></html>';

async function open(w, href = HOME, { prepare, viewport } = {}) {
  const context = await browser.newContext({ viewport: viewport || { width: 1280, height: 800 } });
  const errors = [];
  await context.exposeFunction('__levantWorker', (message) => w.worker(message));
  await context.exposeFunction('__levantStorageGet', (keys) => {
    if (keys === null || keys === undefined) return structuredClone(w.storage);
    const list = Array.isArray(keys) ? keys : [keys];
    return Object.fromEntries(list.filter((k) => k in w.storage).map((k) => [k, w.storage[k]]));
  });
  await context.exposeFunction('__levantStorageSet', (items) => { Object.assign(w.storage, items); });
  await context.exposeFunction('__levantStorageRemove', (keys) => { for (const k of Array.isArray(keys) ? keys : [keys]) delete w.storage[k]; });
  await context.addInitScript(STUB);
  await context.route('https://starlink.com/**', async (route) => {
    const request = route.request();
    const url = new URL(request.url());
    if (url.pathname.startsWith('/__ext/')) return route.fulfill({ contentType: 'application/javascript', body: '' });
    if (url.pathname.startsWith('/api/')) {
      w.requests.push({ method: request.method(), url: url.pathname + url.search, at: Date.now() });
      w.lastBody = request.postData();
      if (w.stall && w.stall(request.method(), url.pathname + url.search)) return;
      const slow = w.apiDelay[url.pathname];
      if (slow) await new Promise((r) => setTimeout(r, slow));
      const answer = w.api(request.method(), url.pathname + url.search);
      if (answer && answer.raw !== undefined) return route.fulfill({ status: answer.status || 200, contentType: answer.contentType, body: answer.raw });
      return answer
        ? route.fulfill({ status: answer.status || 200, contentType: 'application/json', body: JSON.stringify(answer.body) })
        : route.fulfill({ status: 404, contentType: 'application/json', body: '{}' });
    }
    w.requests.push({ method: request.method(), url: url.pathname, document: true });
    return route.fulfill({ contentType: 'text/html', body: PAGE });
  });
  const page = await context.newPage();
  page.on('pageerror', (e) => errors.push(e.message));
  await page.goto(href);
  if (prepare) await page.evaluate(prepare);
  for (const file of STYLES) await page.addStyleTag({ path: path.join(dir, file) });
  for (const file of SCRIPTS) await page.addScriptTag({ path: path.join(dir, file) });
  await page.waitForFunction(() => document.getElementById('levant-overlay-host') !== null);
  return { context, page, errors };
}

const until = async (condition, ms = 4000) => {
  const start = Date.now();
  while (!(await condition())) {
    if (Date.now() - start > ms) throw new Error('timed out waiting');
    await new Promise((r) => setTimeout(r, 25));
  }
};

const host = (page) => page.locator('#levant-overlay-host');
const inApp = (page, selector) => page.locator(`#levant-overlay-host ${selector}`);
const toast = (page) => page.locator('#slrc-toast').textContent();
const card = (page, key) => inApp(page, `section[aria-labelledby="levant-card-${key}"] dl`).textContent();
/** The line: Starlink's service card and device card. */
const lineText = async (page) => (await card(page, 'service')) + (await card(page, 'device'));
const ready = (page) => until(async () => (await card(page, 'account')).includes('271'));
/** Keys to the page, not to a field: nothing focused. */
const blur = (page) => page.evaluate(() => document.activeElement && document.activeElement.blur && document.activeElement.blur());

const failures = [];
let passed = 0;
async function check(name, fn) {
  // LEVANT_ONLY=<text> runs the matching cases alone (mutation runs).
  if (process.env.LEVANT_ONLY && !name.includes(process.env.LEVANT_ONLY)) return;
  const w = world();
  let session = null;
  try {
    await fn(w, async (...args) => (session = await open(w, ...args)));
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

// 0.10.3 reserved the top 56px of this bar for the mail helper's code
// button, which sat centred over every account page and covered the tabs.
// The boundary now (0.10.4): no code button on Home at all — it lives on
// Starlink's Settings page (ops-content-routes.mjs) — so no strip is kept,
// and nothing of the page covers any part of the bar, at any width.
await check('no code button on Home and no strip kept for one: the top bar starts at the top, uncovered, at any width', async (w, start) => {
  const { page } = await start();
  await ready(page);
  await page.waitForTimeout(300);
  assert.equal(await page.locator('#smh-host').count(), 0, 'the code button is on Home');
  const covered = [];
  const strips = [];
  for (const width of [1440, 1280, 1024, 960, 820, 768, 711, 600, 480, 430, 390, 360]) {
    await page.setViewportSize({ width, height: 800 });
    const found = await page.evaluate((wd) => {
      const root = document.getElementById('levant-overlay-host').shadowRoot;
      const bar = root.querySelector('.topbar');
      const first = root.querySelector('.topbar .brand').getBoundingClientRect();
      const hidden = [...root.querySelectorAll('.tabs .tab, .chips .chip, .topbar .tool, .topbar .brand, .identity .title, .identity .sub')]
        .filter((el) => el.getBoundingClientRect().width > 0)
        .filter((el) => {
          const r = el.getBoundingClientRect();
          // Its whole visible width, not one point: a button covers a band.
          for (let x = r.left + 2; x < r.right - 1; x += 6) {
            const hit = document.elementFromPoint(x, r.top + r.height / 2);
            if (!hit || hit.id !== 'levant-overlay-host') return true;
          }
          return false;
        }).map((el) => wd + ':' + el.className);
      return { hidden, padTop: parseFloat(getComputedStyle(bar).paddingTop), brandTop: first.top };
    }, width);
    covered.push(...found.hidden);
    if (found.padTop > 12 || found.brandTop > 40) strips.push(`${width}: padding ${found.padTop}, brand at ${found.brandTop}`);
  }
  assert.deepEqual(covered, []);
  assert.deepEqual(strips, [], 'a strip is still kept at the top of the bar');
});

await check('LEVANT is the screen: one closed host, full viewport, expanded by default', async (w, start) => {
  const { page } = await start();
  assert.equal(await page.locator('#levant-overlay-host').count(), 1);
  assert.deepEqual(await page.evaluate(() => window.__shadowModes), ['closed']);
  const app = inApp(page, '.app');
  await app.waitFor();
  const box = await app.boundingBox();
  assert.deepEqual([box.x, box.y, box.width, box.height], [0, 0, 1280, 800], 'not the whole viewport');
  assert.equal(await inApp(page, '.pill').count(), 0, 'a small panel is the default');
  // Starlink is underneath: a point on its page lands on LEVANT.
  assert.equal(await page.evaluate(() => { const r = document.getElementById('page-input').getBoundingClientRect(); return document.elementFromPoint(r.x + 2, r.y + 2).id; }), 'levant-overlay-host');
  assert.equal(await host(page).evaluate((el) => el.textContent), '', 'LEVANT\'s text leaked into the light DOM');
});

await check('Home alone fills it: Starlink\'s own line list, GETs only, no Subscriptions visit', async (w, start) => {
  const { page } = await start();
  await ready(page);
  await until(async () => (await lineText(page)).includes('4PBA068083778CT'));
  const line = await lineText(page);
  for (const expected of [SL, '4PBA068083778CT', 'KIT083778CT'.slice(0, 3), S.overlay_provider_active, 'Roam - Unlimited']) {
    assert.ok(line.includes(expected), `missing ${expected}`);
  }
  assert.ok((await card(page, 'billing')).includes(ACC));
  assert.equal(w.reads('/api/webagg/v2/accounts/service-lines'), 1, 'the list was not read, or read twice');
  assert.deepEqual(w.writes(), [], 'starting up wrote something');
  // The one non-GET is Starlink's telemetry-cache query, exactly as its own device page sends it.
  await until(async () => w.queries().length === 1);
  assert.deepEqual(w.telemetryBodies.map((b) => JSON.parse(b)), [{ filters: [{ operator: 'in', field: 'DeviceId', value: ['ut40208f0a-c900191c-18e76629', 'Router-0100000000000000010D2A00'] }] }]);
  assert.ok(!w.requests.some((r) => /SpaceX\.API\.Device/.test(r.url)), 'the device command channel was used');
  assert.ok(!w.requests.some((r) => r.document && r.url.includes('subscriptions')), 'the page was sent to Subscriptions');
  const message = w.messages.find((m) => m.type === 'opsAccountContext');
  assert.equal(message.identity.dishSerialNumber, '4PBA068083778CT');
  assert.ok(!('accountNumber' in message) && !('account_number' in message), 'the page named an account');
  assert.equal(await inApp(page, '.identity .title').textContent(), '271');
  // One line: no chooser, not even an empty strip.
  assert.equal(await inApp(page, '.lines').isVisible(), false);
  // Actions that need a line have one, from the bootstrap.
  await until(async () => !(await inApp(page, '[data-action="ops.syncLevant"]').isDisabled()));
});

await check('while Starlink is still being read, nothing says it failed', async (w, start) => {
  w.apiDelay['/api/webagg/v2/accounts/service-lines'] = 900;
  const { page } = await start();
  await inApp(page, '.app').waitFor();
  const early = await inApp(page, '.app').textContent();
  assert.ok(!early.includes(S.overlay_value_unreadable), 'a read still running showed as failed');
  assert.ok((await inApp(page, '.chips').textContent()).includes(S.overlay_starlink_loading));
  await until(async () => (await lineText(page)).includes('4PBA068083778CT'));
  assert.ok((await inApp(page, '.chips').textContent()).includes(S.overlay_starlink_ok));
});

const sleep = (ms) => new Promise((r) => setTimeout(r, ms));

for (const notReady of [401, 'html']) {
  await check(`a session still coming up (${notReady === 401 ? '401' : 'a login page'}) fills the page by itself — no «تحديث», no failure meanwhile`, async (w, start) => {
    w.sessionReadyAt = Number.POSITIVE_INFINITY;
    w.notReady = notReady;
    const { page } = await start();
    await inApp(page, '.app').waitFor();
    w.sessionReadyAt = Date.now() + 1800;
    const seen = [];
    const deadline = Date.now() + 8000;
    for (;;) {
      const text = await inApp(page, '.app').textContent();
      seen.push(text);
      if (text.includes('4PBA068083778CT') && (await card(page, 'account')).includes('271')) break;
      assert.ok(Date.now() < deadline, 'the page never filled by itself');
      await sleep(40);
    }
    for (const text of seen) {
      assert.ok(!text.includes(S.overlay_value_unreadable), 'a session still coming up was drawn as a failed read');
      assert.ok(!text.includes(S.overlay_starlink_lines_unreadable), 'a session still coming up was drawn as an unreadable list');
      assert.ok(!text.includes(S.overlay_starlink_no_lines), 'a session still coming up was drawn as "no lines"');
    }
    assert.ok(seen.some((text) => text.includes(S.overlay_starlink_loading)), 'the screen never said it was loading');
    const device = await card(page, 'device');
    for (const expected of [SL, '4PBA068083778CT', 'KIT3778CT', '40208f0a-c900191c-18e76629', S.overlay_uptime.split(' ')[0]]) assert.ok(device.includes(expected), `missing ${expected}`);
    const service = await card(page, 'service');
    for (const expected of ['Roam - Unlimited', S.overlay_provider_active, '42.5 GB']) assert.ok(service.includes(expected), `missing ${expected}`);
    const billing = await card(page, 'billing');
    for (const expected of [ACC, '2026-09-13 → 2026-10-12', S.overlay_payment_method_present]) assert.ok(billing.includes(expected), `missing ${expected}`);
    assert.deepEqual(w.writes(), [], 'starting up wrote something');
    // Settled: the retries stop.
    const lists = w.reads('/api/webagg/v2/accounts/service-lines');
    assert.ok(lists >= 2 && lists <= 7, `${lists} list reads`);
    await sleep(2500);
    assert.equal(w.reads('/api/webagg/v2/accounts/service-lines'), lists, 'kept reading after the page settled');
    await until(async () => !(await inApp(page, '[data-action="ops.syncLevant"]').isDisabled()));
  });
}

await check('a button pressed while Starlink is still coming up says so and runs nothing', async (w, start) => {
  w.sessionReadyAt = Number.POSITIVE_INFINITY;
  const { page } = await start();
  await inApp(page, '.app').waitFor();
  await blur(page);
  await page.keyboard.press('Alt+Shift+KeyS');
  await until(async () => (await toast(page)).includes(S.act_refused_starlink_loading));
  assert.equal(w.count('opsProviderSync'), 0);
  assert.deepEqual(w.writes(), []);
});

await check('the details of one account never stay on screen for the next', async (w, start) => {
  const { page } = await start();
  await ready(page);
  await inApp(page, '.tabs .tab:nth-child(2)').click();
  await until(async () => (await inApp(page, '.details table').count()) === 1);
  w.selected = ACC2;
  w.levant = () => matched('M272');
  await page.evaluate((href) => history.pushState({}, '', href), HOME2);
  await until(async () => (await card(page, 'account')).includes('M272'));
  assert.equal(await inApp(page, '.details').isVisible(), false, 'the last account\'s details stayed open');
  await inApp(page, '.tabs .tab:nth-child(2)').click();
  await until(async () => (await inApp(page, '.details table').count()) === 1);
  assert.ok(w.requests.some((r) => r.url.startsWith(`/api/webagg/v1/public/payments/account/${ACC2}`)), 'the new account\'s payments were not read');
});

/*
 * The owner's case (0.10.0): «حساب الفوترة» from its shortcut, the contact
 * already there — and afterwards every account button stayed disabled with
 * «هذا الإجراء غير متاح الآن», only «التقرير» usable. The screen read the page
 * again inside the billing cool-down and stored "another operation is
 * running" as each action's availability. Now the lock is drawn live and
 * ends by itself: no refresh, no read, no navigation.
 */
const ACCOUNT_BUTTONS = ['ops.executeAll', 'ops.syncLevant', 'ops.pause', 'ops.dataSharing', 'ops.billingContact'];
const button = (page, id) => inApp(page, `[data-action="${id}"]`);
const startBilling = {
  shortcut: async (page) => { await blur(page); await page.keyboard.press('Alt+Shift+KeyC'); },
  overlay: async (page) => { await button(page, 'ops.billingContact').click(); },
  // The floating menu is the MINIMIZED screen's way in (0.10.4): while
  // LEVANT is the screen its own buttons are, and the menu is not drawn.
  menu: async (page) => {
    await inApp(page, '.topbar .primary').click();
    await inApp(page, '.pill').waitFor();
    await page.locator('#slrc-menu-btn').click();
    await page.locator('#slrc-add-btn').click();
    await inApp(page, '.pill').click();
    await inApp(page, '.app').waitFor();
  },
};
for (const [source, start] of Object.entries(startBilling)) {
  await check(`after a billing contact from the ${source}, the account buttons come back by themselves when its cool-down ends`, async (w, run) => {
    const { page } = await run();
    await ready(page);
    for (const id of ACCOUNT_BUTTONS) await until(async () => !(await button(page, id).isDisabled()));
    const asked = w.count('opsAccountContext');
    await start(page);
    // Billing ran, found the contact already there, and finished. An
    // existing assignment holds no slot, so none is given back (2026-11-20:
    // the one billing flow releases only a reservation it took).
    await until(async () => (await button(page, 'ops.billingContact').textContent()).includes('✓'));
    assert.equal(w.count('opsReleaseBilling'), 0);
    // The screen reads the page again for the operation — inside the cool-down.
    await until(async () => w.count('opsAccountContext') > asked);
    await until(async () => (await button(page, 'ops.syncLevant').textContent()).includes(S.act_wait_current_operation));
    assert.ok((await button(page, 'ops.billingContact').textContent()).includes('✓'), 'the read did not land inside the cool-down; the case was not exercised');
    for (const id of ACCOUNT_BUTTONS.filter((x) => x !== 'ops.billingContact')) {
      assert.equal(await button(page, id).isDisabled(), true, `${id} usable during the cool-down`);
      assert.ok((await button(page, id).textContent()).includes(S.act_wait_current_operation), id);
    }
    assert.equal(await button(page, 'ops.copyReport').isDisabled(), false, 'the report was blocked by an account write');
    // A press cannot go around it.
    await blur(page);
    await page.keyboard.press('Alt+Shift+KeyS');
    await until(async () => (await toast(page)).includes(S.act_refused_group_busy));
    assert.equal(w.count('opsProviderSync'), 0);
    // The cool-down ends: nothing is read, nothing reloads — the buttons simply come back.
    const lists = w.reads('/api/webagg/v2/accounts/service-lines');
    const documents = w.requests.filter((r) => r.document).length;
    const askedAfter = w.count('opsAccountContext');
    for (const id of ACCOUNT_BUTTONS) {
      await until(async () => !(await button(page, id).isDisabled()), 6000)
        .catch(async () => { throw new Error(`${id} still disabled after the cool-down: ${await button(page, id).textContent()}`); });
    }
    for (const id of ACCOUNT_BUTTONS) {
      const text = await button(page, id).textContent();
      assert.ok(!text.includes(S.act_refused_unavailable) && !text.includes(S.act_wait_current_operation), `${id}: ${text}`);
    }
    // A real refusal is still a refusal, with its own words.
    assert.equal(await button(page, 'ops.reactivate').isDisabled(), true);
    assert.ok((await button(page, 'ops.reactivate').textContent()).includes(S.ops_reactivate_refused_already_active));
    assert.equal(await button(page, 'ops.copyReport').isDisabled(), false);
    assert.equal(w.reads('/api/webagg/v2/accounts/service-lines'), lists, 'the buttons came back only because the page was read again');
    assert.equal(w.count('opsAccountContext'), askedAfter, 'the buttons came back only because LEVANT was asked again');
    assert.equal(w.requests.filter((r) => r.document).length, documents, 'the page navigated');
    // And they work.
    await blur(page);
    await page.keyboard.press('Alt+Shift+KeyS');
    await until(async () => w.count('opsProviderSync') === 1);
  });
}

await check('a cancelled pause gives the account back too', async (w, run) => {
  const { page } = await run();
  await ready(page);
  await until(async () => !(await button(page, 'ops.syncLevant').isDisabled()));
  await blur(page);
  await page.keyboard.press('Alt+Shift+KeyP');
  await page.locator('#slrc-modal').waitFor();
  assert.equal(await button(page, 'ops.syncLevant').isDisabled(), true, 'the lock taken for the dialog was not drawn');
  await page.keyboard.press('Escape');
  await until(async () => (await page.locator('#slrc-modal').count()) === 0);
  for (const id of ACCOUNT_BUTTONS) await until(async () => !(await button(page, id).isDisabled()), 6000);
  assert.deepEqual(w.writes(), []);
});

await check('Starlink\'s own successful read brings LEVANT\'s forward instead of waiting out the delay', async (w, start) => {
  w.sessionReadyAt = Number.POSITIVE_INFINITY;
  const { page } = await start();
  await inApp(page, '.app').waitFor();
  await until(async () => w.reads('/api/webagg/v2/accounts/service-lines') === 1);
  await until(async () => w.reads('/api/webagg/v2/accounts/service-lines') === 2, 3000);   // the first retry, still not ready
  const t0 = Date.now();
  w.sessionReadyAt = t0 + 300;
  // Starlink's app reads its list as soon as its session is up.
  await page.evaluate(() => setTimeout(() => fetch('/api/webagg/v2/accounts/service-lines?page=0&limit=10', { credentials: 'include' }), 450));
  await until(async () => (await lineText(page)).includes('4PBA068083778CT'), 6000);
  // The next scheduled retry was two seconds after the first; readiness came well before it.
  assert.ok(Date.now() - t0 < 1700, `took ${Date.now() - t0} ms: readiness did not start the read`);
});

await check('a real refusal is drawn once, as a failure, and the buttons do not ask Starlink again', async (w, start) => {
  w.listStatus = 404;
  const { page } = await start();
  await until(async () => (await inApp(page, '.chips').textContent()).includes(S.overlay_starlink_lines_unreadable));
  await until(async () => (await inApp(page, '[data-action="ops.syncLevant"]').textContent()).includes(S.ops_service_line_unreadable));
  await sleep(1500);
  assert.equal(w.reads('/api/webagg/v2/accounts/service-lines'), 1, 'a refusal was retried, or each button read the list again');
  // A press is a fresh question: it reads once more, and refuses.
  await blur(page);
  await page.keyboard.press('Alt+Shift+KeyS');
  await until(async () => (await toast(page)).includes(S.ops_service_line_unreadable));
  assert.equal(w.reads('/api/webagg/v2/accounts/service-lines'), 2);
  assert.equal(w.count('opsProviderSync'), 0);
});

await check('what needs attention leads, data sharing shows where it stands, and a payment method is only present', async (w, start) => {
  w.suspensions = ['Past due balance'];
  // The live row (2026-10-03): Starlink's Settings printed type 2 as "Travel".
  w.obligations = [{ accountNumber: ACC, verificationState: 'Required', verificationDeadlineDate: '2026-10-15T00:00:00+00:00', isRestricted: false, configuration: { regionCode: 'global', configurationType: 2, jsonSchema: '{"type":"object"}' } }];
  w.dataSharing = 100;
  const { page } = await start();
  await ready(page);
  await until(async () => (await inApp(page, '.alerts').count()) === 1 && (await inApp(page, '.alert').count()) === 2);
  const alerts = await inApp(page, '.alerts').textContent();
  assert.ok(alerts.includes(S.overlay_alert_suspended) && alerts.includes('Past due balance'));
  assert.ok(alerts.includes(S.overlay_alert_registration) && alerts.includes('Travel') && alerts.includes('2026-10-15'));
  await until(async () => (await inApp(page, '[data-action="ops.dataSharing"]').textContent()).includes(S.overlay_data_sharing_now.replace('{state}', S.overlay_data_sharing_on)));
  const everything = await inApp(page, '.app').textContent();
  for (const secret of ['4242', 'Visa', 'CARD HOLDER']) assert.ok(!everything.includes(secret), `payment detail ${secret} reached the screen`);
  assert.ok((await card(page, 'billing')).includes(S.overlay_payment_method_present));
  assert.deepEqual(w.writes(), []);
});

// 0.14.0 — the panel surfaces a current restriction or a disabled device that
// an "active" subscription would otherwise hide. M1951 (disabled device while
// registration is Completed) and 1359 (enforced travel restriction).
await check('an enforced travel restriction and a disabled device surface as attention — never hidden by «فعّال»', async (w, start) => {
  w.roam = { result: 'ViolatingRoamRestriction', currentRegionCode: 'SY', travelAllowanceDaysUsed: 54, internationalTravelAllowanceDays: 30, disablementReason: 1 };
  w.dishAlerts = [95];
  const { page } = await start();
  await ready(page);
  await until(async () => (await inApp(page, '.alerts').textContent()).includes(S.overlay_alert_travel_violation));
  const alerts = await inApp(page, '.alerts').textContent();
  assert.ok(alerts.includes(S.overlay_alert_travel_violation), 'the enforced travel restriction is not shown');
  assert.ok(alerts.includes(S.overlay_alert_device_disabled), 'the disabled device is not shown');
  // The subscription is active, but the service state badge says it is disabled.
  assert.ok((await inApp(page, '.state').textContent()).includes(S.overlay_service_active_but_disabled), 'the badge still reads plain «فعّال»');
  assert.deepEqual(w.writes(), []);
});

await check('the registration contradiction is flagged: disabled device while registration is Completed (M1951)', async (w, start) => {
  w.obligations = [{ accountNumber: ACC, verificationState: 'Completed', verificationDeadlineDate: '2026-10-21T00:00:00+00:00', isRestricted: false, configuration: { regionCode: 'global', configurationType: 2 } }];
  w.dishAlerts = [95];
  const { page } = await start();
  await ready(page);
  await until(async () => (await inApp(page, '.alerts').textContent()).includes(S.overlay_alert_disabled_despite_registration));
  const alerts = await inApp(page, '.alerts').textContent();
  assert.ok(alerts.includes(S.overlay_alert_device_disabled) && alerts.includes(S.overlay_alert_disabled_despite_registration), alerts);
  // A Completed registration raises no «متطلب تسجيل» alert on its own.
  assert.ok(!alerts.includes(S.overlay_alert_registration), 'a completed registration was shown as a requirement');
  assert.deepEqual(w.writes(), []);
});

await check('a billing suspension: Starlink\'s reason first, its balance, the badge — and «إعادة التفعيل» refused in those words', async (w, start) => {
  // Starlink's account-level category 1 (PastDueBillingSuspension), as its own banner reads it.
  w.suspensions = [1];
  w.balanceDue = 95;
  w.lineFlags = { active: false, isSuspended: true };
  const { page } = await start();
  await ready(page);
  await until(async () => (await inApp(page, '.alerts').textContent()).includes(S.overlay_alert_billing_suspended));
  const alerts = await inApp(page, '.alerts').textContent();
  assert.ok(alerts.includes(S.overlay_alert_billing_suspended_text));
  assert.ok(alerts.includes(S.overlay_alert_billing_balance) && alerts.includes('95'), alerts);
  assert.ok((await card(page, 'service')).includes(S.overlay_suspension_reason_billing));
  assert.ok((await inApp(page, '.app').textContent()).includes(S.overlay_provider_suspended_billing));
  const reactivate = inApp(page, '[data-action="ops.reactivate"]');
  await until(async () => (await reactivate.textContent()).includes(S.ops_reactivate_refused_billing_suspended));
  assert.equal(await reactivate.isDisabled(), true);
  assert.deepEqual(w.writes(), [], 'reading a suspension wrote something');
});

/** The server's ProviderPlanValue for M1696's offers (OperationsAccountContextTest pins it). */
const GR_PACKAGE = {
  'gr-consumer-subscription-roam-100-0526': '100gb',
  'gr-consumer-subscription-mini-mobile-regional-increased-0526': 'unlimited',
};
const grOffers = () => {
  const recurring = (m) => [{ amount: m, isoCurrencyCode: 'EUR', transactionType: 0, effectiveTimestamp: '2026-10-13T00:00:00+00:00' }];
  const later = (m) => ({ effectiveTimestamp: '2026-10-13T00:00:00+00:00', immediateCharges: [], recurringCharges: recurring(m), oneTimeAmount: 0, recurringAmount: m, dataBlocks: [] });
  const now = (m, due) => ({ effectiveTimestamp: null, immediateCharges: [{ amount: due, isoCurrencyCode: 'EUR', transactionType: 0 }], recurringCharges: recurring(m), oneTimeAmount: due, recurringAmount: m, dataBlocks: [] });
  const offer = (productId, description, variants, isStandby = false) => ({ productResponse: { productId, description, isStandby }, variants });
  return {
    currentProduct: { productId: 'gr-standby-mode', isoCurrencyCode: 'EUR', isStandby: true },
    pendingProduct: null,
    changeOptions: [
      offer('gr-consumer-subscription-roam-100-0526', 'التجوال - 100 غيغابايت', [later(45), now(45, 12.5)]),
      offer('gr-consumer-subscription-residential-100-mbps-0526', 'المنازل بسرعة 100 ميغابت في الثانية', [later(35), now(35, 9)]),
      offer('gr-consumer-subscription-mini-mobile-regional-increased-0526', 'التجوال - غير محدود', [now(95, 41.2)]),
      offer('gr-standby-mode', 'وضع الاستعداد', [later(10)], true),
    ],
  };
};

await check('M1696: a gr- Standby line is Standby on the screen AND for the button; the dialog restores LEVANT\'s package; ONE update', async (w, start) => {
  w.product = { productId: 'gr-standby-mode', productDescription: 'وضع الاستعداد' };
  w.lineFlags = { isStandby: true };
  w.options = grOffers;
  w.autoSync = workerQueue();
  w.levant = (message) => ({
    ok: true,
    account: { account_number: '271', details: {
      account_name: 'LEVANT 271', service_status: 'إيقاف مؤقت', payment_due_date: '2026-10-13', last_synced_at: null,
      plan: { package: 'unlimited', source: 'financial_value' }, financial: null, open_plan_change: null,
      device_comparison: sameDevice(message.identity),
    } },
    providerPlan: null,
    ...(message.offered ? { offeredPlans: Object.fromEntries(message.offered.map((o) => [o.productId, serverPlan(GR_PACKAGE[o.productId])])) } : {}),
  });
  const { page } = await start();
  await ready(page);
  assert.ok((await inApp(page, '.app').textContent()).includes(S.overlay_provider_standby));
  const reactivate = inApp(page, '[data-action="ops.reactivate"]');
  // The defect: the badge said Standby and this said «الخط ليس في وضع الاستعداد».
  await until(async () => !(await reactivate.isDisabled()), 6000);
  assert.ok(!(await reactivate.textContent()).includes(S.ops_reactivate_refused_not_standby));

  await reactivate.click();
  await page.locator('#slrc-modal').waitFor();
  const text = await page.locator('#slrc-modal').textContent();
  for (const part of [S.ops_reactivate_package_before, S.ops_reactivate_target_package, S.overlay_package_unlimited, 'التجوال - غير محدود', S.ops_reactivate_recurring, S.ops_reactivate_due_now, S.ops_reactivate_effective_now, '✅ تأكيد إعادة التفعيل', '↩️ إلغاء']) {
    assert.ok(text.includes(part), `the dialog does not say ${part}`);
  }
  assert.ok(!text.includes('المنازل') && !text.includes('100 غيغابايت'), 'another product is in the dialog');
  assert.equal(await page.locator('#slrc-modal input[type="radio"]').count(), 0, 'the employee was asked to choose');
  const asked = w.messages.filter((m) => m.type === 'opsAccountContext' && m.offered).length;
  await page.locator('#slrc-modal input[type="checkbox"]').check();
  await page.locator('#slrc-modal .slrc-modal-primary').click();
  await until(async () => w.updates.length >= 1, 12000);
  await until(async () => w.count('opsReportEvent') >= 1, 12000);
  assert.equal(w.updates.length, 1, 'not exactly one update');
  assert.equal(w.updates[0].url, `/api/webagg/v1/public/subscriptions/line/ref-${SL}/product/gr-consumer-subscription-mini-mobile-regional-increased-0526/update?schedule=false`);
  assert.equal(w.updates[0].body, '{}');
  assert.ok(w.messages.filter((m) => m.type === 'opsAccountContext' && m.offered).length > asked, 'LEVANT was not asked again after Confirm');
  const event = w.messages.find((m) => m.type === 'opsReportEvent');
  assert.equal(event.event.operation, 'service_reactivate');
  assert.equal(event.event.details.reactivation_path, 'standby');
});

await check('a Standby line whose dish is not the one LEVANT recorded: no package is read from that record, and the button says why', async (w, start) => {
  w.product = { productId: 'gr-standby-mode', productDescription: 'وضع الاستعداد' };
  w.lineFlags = { isStandby: true };
  w.options = grOffers;
  w.levant = (message) => ({
    ok: true,
    account: { account_number: '271', details: {
      account_name: 'LEVANT 271', service_status: 'إيقاف مؤقت', payment_due_date: '2026-10-13', last_synced_at: null,
      plan: { package: 'unlimited', source: 'financial_value' }, financial: null, open_plan_change: null,
      // The login names 271; the dish on this line is not 271's recorded one.
      device_comparison: { physical_match: false, fields: {
        serial: { state: 'different', provider: message.identity ? message.identity.dishSerialNumber : null, stored: '4PBA099999999ZZ' },
        kit: { state: 'unknown', provider: null, stored: null },
        ut: { state: 'unknown', provider: null, stored: null },
      } },
      // Another dish: a sync refuses it, so LEVANT says review.
      convergence: verdictIf(message, 'review', { serial: { state: 'review', reason: 'physical_device_mismatch', values_hidden: false,
        provider: message.identity ? message.identity.dishSerialNumber : null, levant: '4PBA099999999ZZ' } }),
    } },
    providerPlan: null,
    ...(message.offered ? { offeredPlans: Object.fromEntries(message.offered.map((o) => [o.productId, serverPlan(GR_PACKAGE[o.productId])])) } : {}),
  });
  const { page } = await start();
  await ready(page);
  const reactivate = inApp(page, '[data-action="ops.reactivate"]');
  await until(async () => (await reactivate.textContent()).includes(S.ops_reactivate_refused_device_not_recorded), 6000);
  assert.equal(await reactivate.isDisabled(), true);
  assert.ok((await inApp(page, '.alerts').textContent()).includes(S.overlay_alert_device_other));
  assert.ok((await inApp(page, '.chips').textContent()).includes(S.overlay_state_needs_review));
  assert.deepEqual(w.updates, []);
});

await check('Standby made with Starlink\'s own button: the screen reads again by itself — twice, then never — and «إعادة التفعيل» is ready', async (w, start) => {
  w.autoSync = workerQueue();
  const { page } = await start();
  await ready(page);
  const reactivate = inApp(page, '[data-action="ops.reactivate"]');
  await until(async () => (await reactivate.textContent()).includes(S.ops_reactivate_refused_already_active));
  const cycles = () => w.reads('/api/webagg/v1/public/subscriptions/query');
  const before = cycles();

  // The employee puts the line into Standby on Starlink's page; the page
  // observer reports the update it saw (inject.js's message, as it posts it).
  w.product = { productId: 'gr-standby-mode', productDescription: 'وضع الاستعداد' };
  w.lineFlags = { isStandby: true };
  w.options = grOffers;
  w.levant = (message) => ({
    ok: true,
    account: { account_number: '271', details: {
      account_name: 'LEVANT 271', service_status: 'فعال', payment_due_date: '2026-10-13', last_synced_at: null,
      plan: { package: 'unlimited', source: 'financial_value' }, financial: null, open_plan_change: null,
      device_comparison: sameDevice(message.identity),
    } },
    providerPlan: null,
    ...(message.offered ? { offeredPlans: Object.fromEntries(message.offered.map((o) => [o.productId, serverPlan(GR_PACKAGE[o.productId])])) } : {}),
  });
  await page.evaluate((sl) => window.postMessage({
    source: 'slrc-observer', v: 1, kind: 'product_update', httpStatus: 200, accepted: true,
    reference: 'ref-' + sl, productId: 'gr-standby-mode', schedule: 'false',
    before: { serviceLineId: sl, active: true, isStandby: false, productId: 'cy-consumer-subscription' },
  }, location.origin), SL);

  // No reload, no button pressed: the screen catches up and the button is usable.
  await until(async () => !(await reactivate.isDisabled()), 13000);
  assert.ok((await inApp(page, '.app').textContent()).includes(S.overlay_provider_standby));
  await new Promise((r) => setTimeout(r, 9000));
  const after = cycles();
  assert.equal(after - before, 2, `rereads after one observed update: ${after - before}`);
  await new Promise((r) => setTimeout(r, 3000));
  assert.equal(cycles(), after, 'it kept reading — a poll');
  assert.deepEqual(w.updates, [], 'reading again wrote something');
});

await check('out of priority data: an active line, a speed warning beside it, and every action as before', async (w, start) => {
  w.outOfPriority = true;
  const { page } = await start();
  await ready(page);
  await until(async () => (await inApp(page, '.alerts').textContent()).includes(S.overlay_alert_priority_exhausted));
  const alerts = await inApp(page, '.alerts').textContent();
  assert.ok(alerts.includes('100 GB'), alerts);
  const service = await card(page, 'service');
  assert.ok(service.includes(S.overlay_provider_active), 'the line no longer reads active');
  assert.ok(service.includes(S.overlay_speed_limited));
  assert.ok(service.includes('100 GB'));
  assert.equal(await inApp(page, '.state').textContent(), S.overlay_provider_active);
  // Being limited stops nothing: the account's actions are offered exactly as before.
  for (const id of ['ops.syncLevant', 'ops.pause', 'ops.dataSharing', 'ops.billingContact', 'ops.executeAll']) {
    await until(async () => !(await inApp(page, `[data-action="${id}"]`).isDisabled()));
  }
  assert.deepEqual(w.writes(), [], 'finding out wrote something');
});

/** LEVANT recording the open package while Starlink's line is on 100 GB — the M501 shape. */
const recordedUnlimited = (number = '271') => (message) => ({
  ok: true,
  account: { account_number: number, details: {
    account_name: 'LEVANT ' + number, service_status: 'فعال', payment_due_date: '2026-10-13', last_synced_at: null, open_plan_change: null,
    plan: { package: 'unlimited', source: 'financial_value' },
    financial: { status: 'مدفوع', value_amount: '130.00', mailbox: 'bg.13' },
    convergence: planVerdict(message, message.plan && message.plan.productId === 'cy-consumer-subscription-roam-100-0526' ? '100gb' : null, 'unlimited'),
  } },
  // LEVANT names the live plan from the product the page sent, and only then.
  providerPlan: message.plan && message.plan.productId === 'cy-consumer-subscription-roam-100-0526' ? { productId: message.plan.productId, ...serverPlan('100gb') } : null,
});

await check('a plan LEVANT has wrong is a warning on the main screen and a chip that says so — matched, not synchronized', async (w, start) => {
  w.product = { productId: 'cy-consumer-subscription-roam-100-0526', productDescription: 'Roam - 100 GB' };
  w.levant = recordedUnlimited();
  const { page } = await start();
  await ready(page);
  await until(async () => (await inApp(page, '.alerts').textContent()).includes(S.overlay_alert_plan_mismatch));
  const alert = await inApp(page, '.alerts').textContent();
  for (const text of [S.overlay_plan_row_starlink, S.overlay_package_100gb, S.overlay_plan_row_levant, S.overlay_package_unlimited, S.overlay_value_never_synced]) {
    assert.ok(alert.includes(text), `the warning does not say ${text}`);
  }
  const chip = await inApp(page, '.chips').textContent();
  assert.ok(chip.includes(S.overlay_state_needs_sync), chip);
  assert.ok(!chip.includes(S.overlay_state_synced + ' ') && !chip.endsWith(S.overlay_state_synced), 'the chip still claims synchronized');
  // The live plan leads the service card; LEVANT's record and its figure are its own.
  assert.ok((await card(page, 'service')).includes(S.overlay_package_100gb));
  const account = await card(page, 'account');
  assert.ok(account.includes(S.overlay_field_stored_plan) && account.includes(S.overlay_package_unlimited));
  assert.ok(account.includes(S.overlay_field_levant_value) && account.includes(S.overlay_value_plan_price_unknown));
  // The page's product went to LEVANT; nothing was written to find out.
  assert.deepEqual(w.messages.filter((m) => m.type === 'opsAccountContext').at(-1).plan, w.product);
  assert.deepEqual(w.writes(), []);
  assert.equal(w.count('opsProviderSync'), 0, 'a mismatch synced LEVANT by itself');
});

// Retired entry points must not reappear for an approved request or a claim
// held by another employee. The request itself remains visible read-only.
for (const execution of [null, 'in_progress', 'unresolved', 'scheduled', 'verified']) {
  await check(`retired plan action: ${execution || 'approved'} stays read-only; saved shortcut cannot claim or write`, async (w, start) => {
    w.product = { productId: PLAN_UNLIMITED, productDescription: 'Roam - Unlimited' };
    w.stored = 'unlimited';
    w.request = { reference: 'PLN0001', current_package: '100gb', target_package: 'unlimited', execution };
    w.levant = withPlanRequest(w);
    w.storage.levantShortcutSettings = { version: 1, enabled: true, bindings: { 'ops.planChange': 'Alt+Shift+KeyQ' } };
    const { page } = await start();
    await ready(page);
    assert.equal(await inApp(page, '[data-action="ops.planChange"]').count(), 0);
    assert.equal(await page.locator('#slrc-plan-btn').count(), 0);
    const account = await card(page, 'account');
    assert.ok(account.includes('PLN0001'), 'the open request disappeared');
    if (execution) assert.ok(account.includes(S['overlay_plan_execution_' + execution]), 'the held outcome disappeared');
    if (execution === 'verified') assert.ok(!(await inApp(page, '.alerts').textContent()).includes(S.overlay_alert_plan_request_changed));
    await blur(page);
    await page.keyboard.press('Alt+Shift+KeyQ');
    await page.waitForTimeout(150);
    assert.equal(await page.locator('#slrc-modal').count(), 0);
    assert.equal(w.claims.length, 0);
    assert.deepEqual(w.updates, []);
    assert.deepEqual(w.results, []);
    assert.equal(w.count('opsReportEvent'), 0);
    // Control: the retained manual sync still reaches LEVANT.
    await inApp(page, '[data-action="ops.syncLevant"]').click();
    await until(async () => w.count('opsProviderSync') === 1);
    assert.deepEqual(w.updates, []);
    assert.equal(w.claims.length, 0);
  });
}

// ---- the page's floating buttons, «⋯», and a phone -----------------------------------------
//
// 0.10.3 kept 168px of empty space at the end of the phone layout so the last
// action could be scrolled clear of the page's floating hamburger and power
// button, which sat ABOVE LEVANT. The boundary now (0.10.4): those buttons are
// not drawn while LEVANT is the screen — its «⋯» has export and sign-out — and
// on a phone not even when it is minimized. Nothing is left to keep clear of.

const floating = (page) => page.evaluate(() => ['slrc-menu-btn', 'slrc-logout-btn', 'slrc-menu'].map((id) => {
  const el = document.getElementById(id);
  return el ? getComputedStyle(el).display !== 'none' : null;
}));

await check('desktop: the floating buttons give way while LEVANT is the screen, and come back when it is minimized', async (w, start) => {
  const { page } = await start();
  await ready(page);
  assert.deepEqual(await floating(page), [false, false, false], 'a floating button is drawn over LEVANT');
  await inApp(page, '.topbar .primary').click();
  await inApp(page, '.pill').waitFor();
  assert.deepEqual((await floating(page)).slice(0, 2), [true, true], 'minimized on a desktop, the floating buttons are gone');
  await page.locator('#slrc-menu-btn').click();
  assert.equal(await page.locator('#slrc-menu').evaluate((el) => el.classList.contains('slrc-show')), true);
  // Restored: the open menu closes and the buttons step aside again.
  await inApp(page, '.pill').click();
  await inApp(page, '.app').waitFor();
  assert.deepEqual(await floating(page), [false, false, false]);
  assert.equal(await page.locator('#slrc-menu').evaluate((el) => el.classList.contains('slrc-show')), false);
});

await check('«⋯» holds export and sign-out through the registry: a popover, Escape and outside clicks close it, sign-out runs once', async (w, start) => {
  const { page } = await start();
  await ready(page);
  const trigger = inApp(page, '.more-trigger');
  assert.equal(await trigger.getAttribute('aria-expanded'), 'false');
  await trigger.click();
  assert.equal(await trigger.getAttribute('aria-expanded'), 'true');
  const items = await inApp(page, '.more-item').evaluateAll((els) => els.map((e) => [e.dataset.action, e.textContent, e.getAttribute('role')]));
  assert.deepEqual(items, [['ops.exportAccounts', S.act_export_accounts, 'menuitem'], ['starlink.logout', S.act_logout, 'menuitem']]);
  // A popover under the trigger, not a sheet across the screen.
  const box = await inApp(page, '.more-menu').boundingBox();
  const at = await trigger.boundingBox();
  assert.ok(box.y >= at.y + at.height && box.width < 400 && box.y + box.height < 400, JSON.stringify({ box, at }));
  await page.keyboard.press('Escape');
  await until(async () => (await trigger.getAttribute('aria-expanded')) === 'false');
  assert.equal(await inApp(page, '.more-menu').isVisible(), false);
  assert.equal(await page.evaluate(() => document.getElementById('levant-overlay-host').shadowRoot.activeElement.className), 'tool more-trigger', 'the focus did not come back to «⋯»');
  await trigger.click();
  await page.mouse.click(640, 600);
  await until(async () => (await trigger.getAttribute('aria-expanded')) === 'false');
  // Sign-out from «⋯»: the registry's one implementation, once.
  await trigger.click();
  await inApp(page, '.more-item[data-action="starlink.logout"]').click();
  await until(async () => w.requests.some((r) => r.method === 'DELETE' && r.url === '/api/auth/v1/session'));
  assert.equal(w.requests.filter((r) => r.method === 'DELETE' && r.url === '/api/auth/v1/session').length, 1);
});

/**
 * One phone width, every item of the acceptance matrix, including an open
 * plan-change request displayed as information without an automatic action.
 */
async function phoneMatrix(w, start, width, height) {
  w.product = { productId: PLAN_100, productDescription: 'Roam - 100 GB' };
  w.stored = '100gb';
  w.request = { reference: 'PLN0001', current_package: '100gb', target_package: 'unlimited' };
  w.levant = withPlanRequest(w);
  // A warning on screen too, so "nothing covers the warning" has one to check.
  w.obligations = [{ accountNumber: ACC, verificationState: 'Required', verificationDeadlineDate: '2026-11-01T00:00:00+00:00', isRestricted: false, configuration: { regionCode: 'global', configurationType: 2, jsonSchema: '{"type":"object"}' } }];
  const { page } = await start(HOME, { viewport: { width, height } });
  await ready(page);
  await until(async () => !(await inApp(page, '[data-action="ops.pause"]').isDisabled()));
  const m = await page.evaluate(() => {
    const root = document.getElementById('levant-overlay-host').shadowRoot;
    const q = (s) => root.querySelector(s);
    const box = (el) => { const r = el.getBoundingClientRect(); return { top: Math.round(r.top), bottom: Math.round(r.bottom), left: Math.round(r.left), right: Math.round(r.right), width: Math.round(r.width), height: Math.round(r.height) }; };
    const app = q('.app');
    const visible = (el) => el && el.getBoundingClientRect().width > 0 && getComputedStyle(el).display !== 'none';
    const covered = [...root.querySelectorAll('.topbar .brand, .identity .title, .more-trigger, .tabs .tab, .chips .chip, .tools .tool, .alert strong')]
      .filter((el) => { const r = el.getBoundingClientRect(); const hit = document.elementFromPoint(r.left + r.width / 2, r.top + r.height / 2); return !hit || hit.id !== 'levant-overlay-host'; })
      .map((el) => el.className || el.tagName);
    const dts = [...root.querySelectorAll('section[aria-labelledby="levant-card-account"] dt')];
    return {
      vw: window.innerWidth,
      docWidth: document.documentElement.scrollWidth,
      appWidth: app.scrollWidth, appClient: app.clientWidth,
      appScrolls: getComputedStyle(app).overflowY,
      mainOverflow: getComputedStyle(q('.main')).overflowY,
      bar: box(q('.topbar')), barPosition: getComputedStyle(q('.topbar')).position, barDisplay: getComputedStyle(q('.topbar')).display,
      alerts: box(q('.alerts')),
      brand: box(q('.topbar .brand')), identity: box(q('.identity')), more: box(q('.more-trigger')),
      tabs: box(q('.tabs')), chips: box(q('.chips')), tools: [...root.querySelectorAll('.tools .tool')].map(box),
      chipRows: new Set([...root.querySelectorAll('.chips .chip')].map((c) => Math.round(c.getBoundingClientRect().top))).size,
      cards: [...root.querySelectorAll('.main .card')].filter(visible).map(box),
      dt: box(dts[0]), dd: box(dts[0].nextElementSibling),
      actions: [...root.querySelectorAll('.action')].map(box),
      kbd: [...root.querySelectorAll('.action .kbd')].filter(visible).length,
      plan: !!q('[data-action="ops.planChange"]'),
      covered,
    };
  });
  const tag = `${width}px`;
  // 1. no page-level sideways scroll
  assert.ok(m.docWidth <= m.vw, `${tag}: the page scrolls sideways (${m.docWidth})`);
  assert.ok(m.appWidth <= m.appClient + 1, `${tag}: LEVANT scrolls sideways (${m.appWidth} > ${m.appClient})`);
  // 2. one scroll surface: the screen, not a box inside it
  assert.equal(m.appScrolls, 'auto', tag);
  assert.equal(m.mainOverflow, 'visible', `${tag}: the cards scroll inside the screen`);
  // 3. an explicit grid, kept at the top
  assert.equal(m.barDisplay, 'grid', `${tag}: the top bar is not a grid`);
  assert.equal(m.barPosition, 'sticky', tag);
  // 4. row 1: brand, identity and «⋯» side by side
  assert.ok(m.more.top < m.tabs.top && m.brand.top < m.tabs.top && m.identity.top < m.tabs.top, `${tag}: row 1 is not above the tabs`);
  // 5. «⋯» is a touch target
  assert.ok(m.more.width >= 44 && m.more.height >= 44, `${tag}: «⋯» ${m.more.width}×${m.more.height}`);
  // 6. row 2: the two views, the full width
  assert.ok(m.tabs.width >= m.bar.width - 32, `${tag}: the tabs are not full width (${m.tabs.width}/${m.bar.width})`);
  // 7. row 3: both states, below the tabs, one row
  assert.ok(m.chips.top >= m.tabs.bottom, `${tag}: the chips are not below the tabs`);
  assert.equal(m.chipRows, 1, `${tag}: the chips wrapped onto ${m.chipRows} rows`);
  // 8. row 4: refresh and minimize, below the chips, touch-sized, one row
  assert.equal(m.tools.length, 2);
  assert.ok(m.tools.every((t) => t.top >= m.chips.bottom && t.height >= 44), `${tag}: the tools ${JSON.stringify(m.tools)}`);
  assert.equal(m.tools[0].top, m.tools[1].top, `${tag}: refresh and minimize are not one row`);
  // 9. nothing covers the bar or the warning — the page's buttons, or the
  // bar's own rows spilling past its background over the first card
  assert.deepEqual(m.covered, [], `${tag}: covered`);
  assert.ok(m.bar.bottom >= Math.max(...m.tools.map((t) => t.bottom)), `${tag}: the bar's rows spill past it (${m.bar.bottom})`);
  assert.ok(m.alerts.top >= m.bar.bottom - 1, `${tag}: the warning starts under the bar (${m.alerts.top} < ${m.bar.bottom})`);
  // 10. one column of cards
  assert.ok(m.cards.length >= 4 && m.cards.every((c) => c.left === m.cards[0].left && c.right === m.cards[0].right), `${tag}: the cards are not one column`);
  // 11. a label over its value at 480px and below, beside it above
  if (width <= 480) assert.ok(m.dd.top >= m.dt.bottom - 1, `${tag}: the label is not over its value`);
  else assert.ok(Math.abs(m.dd.top - m.dt.top) < 4, `${tag}: the label is not beside its value`);
  // 12. full-width actions, touch-sized
  assert.ok(m.actions.every((a) => a.width >= m.cards[0].width - 40 && a.height >= 44), `${tag}: an action is narrow or short`);
  // 13. no keyboard labels on a phone
  assert.equal(m.kbd, 0, `${tag}: shortcut labels are drawn`);
  // 14. An approved request never restores the retired action.
  assert.equal(m.plan, false, tag);
  // 15. the floating buttons are not drawn
  assert.deepEqual(await floating(page), [false, false, false], `${tag}: a floating button is drawn`);
  // 16. the sticky bar stays at the top while the screen scrolls
  const after = await page.evaluate(() => {
    const root = document.getElementById('levant-overlay-host').shadowRoot;
    const app = root.querySelector('.app');
    app.scrollTop = app.scrollHeight;
    const last = [...root.querySelectorAll('.action')].at(-1).getBoundingClientRect();
    const hit = document.elementFromPoint(last.left + last.width / 2, last.top + last.height / 2);
    return { barTop: Math.round(root.querySelector('.topbar').getBoundingClientRect().top), lastBottom: last.bottom, lastFree: !!hit && hit.id === 'levant-overlay-host', scrolled: app.scrollTop > 0 };
  });
  assert.ok(after.scrolled, `${tag}: nothing scrolled`);
  assert.equal(after.barTop, 0, `${tag}: the top bar scrolled away`);
  assert.ok(after.lastFree && after.lastBottom <= height, `${tag}: the last action is not reachable and clear`);
  // 17. «⋯» is a bottom sheet with a backdrop, touch-sized items, and Escape closes it
  await inApp(page, '.more-trigger').click();
  const sheet = await page.evaluate(() => {
    const root = document.getElementById('levant-overlay-host').shadowRoot;
    const r = root.querySelector('.more-menu').getBoundingClientRect();
    const items = [...root.querySelectorAll('.more-item')].map((b) => Math.round(b.getBoundingClientRect().height));
    return { left: r.left, right: r.right, bottom: r.bottom, items, backdrop: getComputedStyle(root.querySelector('.more-backdrop')).backgroundColor, close: root.querySelector('.more-head .tool').getBoundingClientRect().height };
  });
  assert.ok(sheet.left <= 1 && sheet.right >= width - 1 && Math.abs(sheet.bottom - height) <= 1, `${tag}: «⋯» is not a bottom sheet ${JSON.stringify(sheet)}`);
  assert.ok(sheet.items.length === 2 && sheet.items.every((h) => h >= 44), `${tag}: sheet items ${sheet.items}`);
  assert.notEqual(sheet.backdrop, 'rgba(0, 0, 0, 0)', `${tag}: no backdrop`);
  await page.keyboard.press('Escape');
  await until(async () => (await inApp(page, '.more-menu').isVisible()) === false);
  // 18. details: one sideways row of tabs, the tab's content right under it, a table inside its own scroller
  await inApp(page, '.tabs .tab:nth-child(2)').click();
  await until(async () => (await inApp(page, '.details table').count()) === 1);
  const details = await page.evaluate(() => {
    const root = document.getElementById('levant-overlay-host').shadowRoot;
    const tabs = [...root.querySelectorAll('.dnav button')].map((b) => Math.round(b.getBoundingClientRect().top));
    const nav = root.querySelector('.dnav').getBoundingClientRect();
    const card = root.querySelector('.details .card').getBoundingClientRect();
    const scroller = root.querySelector('.details .table-scroll');
    return { rows: new Set(tabs).size, scrolls: root.querySelector('.dnav').scrollWidth > root.querySelector('.dnav').clientWidth || nav.width >= window.innerWidth - 40, gap: card.top - nav.bottom, inScroller: !!scroller && scroller.contains(root.querySelector('.details table')), doc: document.documentElement.scrollWidth, app: root.querySelector('.app').scrollWidth, appClient: root.querySelector('.app').clientWidth };
  });
  assert.equal(details.rows, 1, `${tag}: the details tabs are not one row`);
  assert.ok(details.gap >= 0 && details.gap <= 24, `${tag}: the content is not right under the tabs (${details.gap})`);
  assert.ok(details.inScroller, `${tag}: the table is not in its own scroller`);
  assert.ok(details.doc <= width && details.app <= details.appClient + 1, `${tag}: the details overflow the page`);
  // 19. minimized on a phone: only «LEVANT ↑»
  await inApp(page, '.topbar .primary').click();
  await inApp(page, '.pill').waitFor();
  assert.deepEqual(await floating(page), [false, false, false], `${tag}: minimized, a floating button came back on a phone`);
  const pill = await inApp(page, '.pill').boundingBox();
  assert.ok(pill.height >= 40 && pill.y + pill.height <= height, `${tag}: the pill ${JSON.stringify(pill)}`);
  await inApp(page, '.pill').click();
  await inApp(page, '.app').waitFor();
  // 20. A retained destructive action confirmation fits the screen, buttons and all.
  await inApp(page, '.tabs .tab:nth-child(1)').click();
  await until(async () => !(await inApp(page, '[data-action="ops.pause"]').isDisabled()), 6000);
  await inApp(page, '[data-action="ops.pause"]').click();
  await page.locator('#slrc-modal').waitFor();
  assert.ok((await page.locator('#slrc-modal').textContent()).includes(SL), tag);
  const dialog = await page.evaluate(() => {
    const box = document.querySelector('#slrc-modal .slrc-modal-box').getBoundingClientRect();
    const buttons = [...document.querySelectorAll('#slrc-modal .slrc-modal-btn')].map((b) => b.getBoundingClientRect());
    return { left: box.left, right: box.right, top: box.top, bottom: box.bottom, buttons: buttons.map((b) => ({ h: b.height, left: b.left, right: b.right })), doc: document.documentElement.scrollWidth };
  });
  assert.ok(dialog.left >= 0 && dialog.right <= width && dialog.top >= 0 && dialog.bottom <= height, `${tag}: the dialog leaves the screen ${JSON.stringify(dialog)}`);
  assert.ok(dialog.buttons.every((b) => b.h >= 40 && b.left >= dialog.left && b.right <= dialog.right), `${tag}: dialog buttons ${JSON.stringify(dialog.buttons)}`);
  await page.keyboard.press('Escape');
  assert.deepEqual(w.writes(), [], `${tag}: the matrix wrote something`);
}

for (const [width, height] of [[360, 780], [390, 844], [430, 932], [711, 898]]) {
  await check(`phone ${width}px: the acceptance matrix — grid bar, one scroll, one column, no floating buttons, «⋯» sheet, details, dialog`, async (w, start) => {
    await phoneMatrix(w, start, width, height);
  });
}

// The automatic plan-change UI is retired. The pure plan-change flow/claim
// contract tests remain in their dedicated harnesses; this browser suite
// instead proves absence of the entry point and preservation of held status.

await check('details are read when their tab is opened, and personal data stays out of the table', async (w, start) => {
  const { page } = await start();
  await ready(page);
  assert.equal(w.reads('/api/webagg/v1/public/payments/'), 0, 'payment history read before anybody asked');
  await inApp(page, '.tabs .tab:nth-child(2)').click();
  await inApp(page, '.details').waitFor();
  await until(async () => (await inApp(page, '.details table').count()) === 1);
  const table = await inApp(page, '.details').textContent();
  assert.ok(table.includes('2026-09-13') && table.includes('95 EUR') && table.includes('Captured'));
  for (const personal of ['CUSTOMER FULL NAME', 'customer@example.com', '4242']) assert.ok(!table.includes(personal), `${personal} reached the payments table`);
  assert.equal(w.reads('/api/webagg/v1/public/payments/'), 1);
  // Device health is the telemetry the screen already read — no second query.
  const queries = w.queries().length;
  await inApp(page, '.dnav button[data-tab="device"]').click();
  await until(async () => (await inApp(page, '.details').textContent()).includes(S.overlay_dev_dish_report));
  assert.ok((await inApp(page, '.details').textContent()).includes(S.overlay_device_note));
  assert.equal(w.queries().length, queries, 'the device tab queried Starlink again');
  // Back to work: the operations view, and nothing more was read.
  await inApp(page, '.tabs .tab:nth-child(1)').click();
  await inApp(page, '.main').waitFor();
  assert.equal(w.reads('/api/webagg/v1/public/payments/'), 1);
  assert.deepEqual(w.writes(), []);
});

await check('several lines are offered and none assumed; a line-bound action waits for the pick', async (w, start) => {
  w.selected = ACC3;
  const { page } = await start();
  await until(async () => (await inApp(page, '.line').count()) === 2);
  assert.deepEqual(await inApp(page, '.line').evaluateAll((els) => els.map((e) => e.getAttribute('aria-pressed'))), ['false', 'false']);
  await until(async () => (await lineText(page)).includes(S.overlay_value_choose_line));
  const line = await lineText(page);
  assert.ok(!line.includes(SERIALS[SL3A]) && !line.includes(SERIALS[SL3B]), 'a line was assumed');
  assert.equal(w.reads(`/api/webagg/v2/accounts/service-line/`), 0, 'a line document was read before a pick');
  // The keyboard cannot sync a line nobody picked.
  await blur(page);
  await page.keyboard.press('Alt+Shift+KeyS');
  await until(async () => (await toast(page)).includes(S.act_refused_choose_line));
  assert.equal(w.count('opsProviderSync'), 0);

  await inApp(page, `.line:has-text("${SL3B}")`).click();
  await until(async () => (await lineText(page)).includes(SERIALS[SL3B]));
  assert.deepEqual(await inApp(page, '.line').evaluateAll((els) => els.map((e) => e.getAttribute('aria-pressed'))), ['false', 'true']);
  await blur(page);
  await page.keyboard.press('Alt+Shift+KeyS');
  await until(async () => w.count('opsProviderSync') === 1);
  const sent = w.messages.find((m) => m.type === 'opsProviderSync');
  assert.equal(sent.snapshot.service_line.service_line_id, SL3B, 'the sync named another line than the one picked');
});

await check('an account with no line says so and refuses line-bound actions', async (w, start) => {
  w.selected = 'ACC_NONE';
  const { page } = await start();
  await until(async () => (await inApp(page, '.chips').textContent()).includes(S.overlay_starlink_no_lines));
  await blur(page);
  await page.keyboard.press('Alt+Shift+KeyP');
  await until(async () => (await toast(page)).includes(S.act_refused_no_lines));
  assert.equal(await page.locator('#slrc-modal').count(), 0);
  assert.deepEqual(w.writes(), []);
});

await check('minimize reveals Starlink, the button restores LEVANT, arriving again opens it', async (w, start) => {
  const { page } = await start();
  page.on('console', (m) => { if (process.env.LEVANT_DEBUG) console.log('   [page]', m.text()); });
  await ready(page);
  await inApp(page, '.topbar .primary').click();
  await inApp(page, '.pill').waitFor();
  assert.equal(await inApp(page, '.app').count(), 0);
  // Starlink is usable underneath.
  await page.locator('#page-input').fill('typed into Starlink');
  assert.equal(await page.locator('#page-input').inputValue(), 'typed into Starlink');
  const pill = await inApp(page, '.pill').boundingBox();
  assert.ok(pill.width < 200 && pill.height < 60, 'the minimized control is not small');
  await inApp(page, '.pill').click();
  await inApp(page, '.app').waitFor();
  // Minimized, then away and back: LEVANT is the screen again.
  await inApp(page, '.topbar .primary').click();
  await inApp(page, '.pill').waitFor();
  await page.evaluate(() => history.pushState({}, '', '/account/settings'));
  assert.equal(await page.locator('#levant-overlay-host').count(), 0);
  await page.evaluate((href) => history.pushState({}, '', href), HOME);
  await inApp(page, '.app').waitFor();
  // Another account while minimized: restoring shows THAT account, never the last one.
  await inApp(page, '.topbar .primary').click();
  await inApp(page, '.pill').waitFor();
  w.selected = ACC2;
  w.levant = () => matched('M272');
  await page.evaluate((href) => history.pushState({}, '', href), HOME2);
  await sleep(200);
  await inApp(page, '.pill').click();
  await until(async () => (await lineText(page)).includes(SERIALS[SL2]));
  await until(async () => (await card(page, 'account')).includes('M272'));
  assert.ok(!(await inApp(page, '.app').textContent()).includes(SERIALS[SL]), 'the previous account stayed on screen');
  // The toggle shortcut does the same as the button.
  await blur(page);
  await page.keyboard.press('Alt+Shift+KeyL');
  await inApp(page, '.pill').waitFor();
  await page.keyboard.press('Alt+Shift+KeyL');
  await inApp(page, '.app').waitFor();
  assert.deepEqual(w.storage, {}, 'the minimized state was persisted');
});

await check('minimized on a page LEVANT never read, a line-bound action still reads the lines first', async (w, start) => {
  const { page } = await start();
  await ready(page);
  await inApp(page, '.topbar .primary').click();
  await inApp(page, '.pill').waitFor();
  // Another account, while minimized: the screen reads nothing…
  w.selected = ACC2;
  await page.evaluate((href) => history.pushState({}, '', href), HOME2);
  await new Promise((r) => setTimeout(r, 300));
  const listReads = w.reads('/api/webagg/v2/accounts/service-lines');
  // …and the sync, pressed now, reads this account's lines and syncs ITS line.
  await blur(page);
  await page.keyboard.press('Alt+Shift+KeyS');
  await until(async () => w.count('opsProviderSync') === 1);
  assert.equal(w.reads('/api/webagg/v2/accounts/service-lines'), listReads + 1);
  const sent = w.messages.find((m) => m.type === 'opsProviderSync');
  assert.equal(sent.snapshot.service_line.service_line_id, SL2, 'the sync named the previous account\'s line');
});

await check('an account switch reads again and shows nothing of the previous account', async (w, start) => {
  const { page } = await start();
  await ready(page);
  await until(async () => (await lineText(page)).includes(SERIALS[SL]));
  w.selected = ACC2;
  w.levant = () => matched('M272');
  await page.evaluate((href) => history.pushState({}, '', href), HOME2);
  await until(async () => (await lineText(page)).includes(SERIALS[SL2]));
  await until(async () => (await card(page, 'account')).includes('M272'));
  const everything = await inApp(page, '.app').textContent();
  for (const stale of [SERIALS[SL], SL, ACC, 'LEVANT 271']) assert.ok(!everything.includes(stale), `stale ${stale}`);
  // However often the route changed, one key press is one invocation.
  for (let i = 0; i < 3; i++) {
    await page.evaluate(() => history.pushState({}, '', '/account/settings'));
    await page.evaluate((href) => history.pushState({}, '', href), HOME2);
  }
  await until(async () => !(await inApp(page, '[data-action="ops.syncLevant"]').isDisabled()));
  const before = w.count('opsProviderSync');
  await blur(page);
  await page.keyboard.press('Alt+Shift+KeyS');
  await until(async () => w.count('opsProviderSync') > before);
  await new Promise((r) => setTimeout(r, 300));
  assert.equal(w.count('opsProviderSync'), before + 1);
});

await check('an answer for a page left behind is never drawn over the newer one', async (w, start) => {
  const first = (message) => message.identity && message.identity.dishSerialNumber === SERIALS[SL];
  // The first account's answer is slow; the second's is not.
  w.delay.opsAccountContext = (message) => (first(message) ? 900 : 0);
  w.levant = (message) => (first(message) ? matched('271') : matched('M272'));
  const { page } = await start();
  await until(async () => w.count('opsAccountContext') === 1);
  w.selected = ACC2;
  await page.evaluate((href) => history.pushState({}, '', href), HOME2);
  await until(async () => (await card(page, 'account')).includes('M272'));
  await new Promise((r) => setTimeout(r, 1200));
  assert.ok((await card(page, 'account')).includes('M272'), 'the older account was drawn last');
  assert.ok(!(await inApp(page, '.app').textContent()).includes('LEVANT 271'));
});

// 0.11.0: «تحليل الاستهلاك» — a read in the panel. It asks Starlink nothing
// the screen did not already ask, shows its verdict in «التفاصيل», and copies
// the report it shows.
await check('«تحليل الاستهلاك» shows its verdict in the details, copies the report, and reads nothing new', async (w, start) => {
  const year = new Date().getUTCFullYear() - (new Date().getUTCMonth() + 1 > 9 ? 0 : 1);
  const at = (m, gb) => ({
    startDate: `${year}-${String(m).padStart(2, '0')}-03T00:00:00+00:00`,
    endDate: `${year}-${String(m + 1).padStart(2, '0')}-03T00:00:00+00:00`,
    totalAmountGB: gb,
    dataUsageSummaryLines: [{ summaryLineType: 1, consumedAmountGB: gb }],
  });
  w.usageHistory = [at(1, 140), at(2, 20), at(3, 30), at(4, 30), at(5, 40), at(6, 35), at(7, 50), at(8, 60), at(9, 55)];
  const { page } = await start(HOME, {
    prepare: () => {
      window.__copied = [];
      Object.defineProperty(navigator, 'clipboard', { configurable: true, value: { writeText: async (text) => { window.__copied.push(text); } } });
    },
  });
  await ready(page);
  const usageReads = () => w.requests.filter((r) => r.url.includes('/data-usage/')).length;
  await until(async () => usageReads() === 1);
  const before = w.requests.length;

  const action = inApp(page, '[data-action="ops.usageAnalysis"]');
  await until(async () => !(await action.isDisabled()));
  assert.ok((await action.textContent()).includes(S.act_usage_analysis));
  await action.click();

  await until(async () => (await page.evaluate(() => window.__copied.length)) === 1);
  const copied = await page.evaluate(() => window.__copied[0]);
  assert.ok(copied.startsWith(S.usage_report_title), copied);
  assert.ok(copied.includes(`${S.usage_report_service_line}: ${SL}`), copied);
  assert.ok(copied.includes(`(${year}-01-03 → ${year}-02-03 UTC): 140.0 GB`), copied);
  assert.ok(copied.includes(`${S.usage_report_verdict}: ${S.usage_verdict_green}`), copied);
  assert.ok(copied.includes(`${S.usage_report_reason}: ${S.usage_reason_low}`), copied);
  assert.ok(!/@|Visa|4242/.test(copied), 'the report carried a login or card detail');

  await until(async () => (await inApp(page, '.details .verdict').count()) === 1);
  assert.equal(await inApp(page, '.details').isHidden(), false, 'the details view was not opened');
  assert.ok((await inApp(page, '.details .verdict').textContent()).includes(S.usage_verdict_green));
  assert.equal(await inApp(page, '.dnav button[data-tab="usage"]').getAttribute('aria-selected'), 'true');
  assert.equal(await inApp(page, '.details tbody tr').count(), 9);
  await until(async () => (await toast(page)).includes(S.usage_toast_copied));

  // Read only, and no second read: nothing was asked of Starlink at all.
  assert.equal(usageReads(), 1, 'the analysis asked Starlink again');
  assert.deepEqual(w.requests.slice(before).filter((r) => !r.document), [], 'the analysis made a request');
  assert.deepEqual(w.updates, [], 'the analysis wrote to Starlink');
});

// The automatic plan-change action is retired across both registry surfaces.
await check('the LEVANT buttons are the registry\'s remaining account actions, with no plan-change entry', async (w, start) => {
  const { page } = await start();
  await ready(page);
  const ids = await inApp(page, '.action').evaluateAll((els) => els.map((e) => e.dataset.action));
  assert.deepEqual(ids, ['ops.executeAll', 'ops.syncLevant', 'ops.pause', 'ops.reactivate', 'ops.dataSharing', 'ops.billingContact', 'ops.copyReport', 'ops.inventoryReport', 'ops.diagnostics', 'ops.usageAnalysis']);
  await until(async () => (await inApp(page, '[data-action="ops.reactivate"]').textContent()).includes(S.ops_reactivate_refused_already_active));
  assert.equal(await inApp(page, '[data-action="ops.reactivate"]').isDisabled(), true);
  const menu = await page.locator('#slrc-menu .slrc-menu-item').evaluateAll((els) => els.map((e) => e.dataset.action));
  assert.deepEqual(menu, ['ops.executeAll', 'ops.syncLevant', 'ops.pause', 'ops.reactivate', 'ops.dataSharing', 'ops.billingContact', 'ops.copyReport', 'ops.exportAccounts']);
});

const reviewedOffer = (overrides = {}) => ({
  token: 'opaque-server-review-token', account_number: '1030', service_line_id: SL,
  from_plan: { name: 'Local Priority 50GB', price_minor: 6500, currency: 'USD' },
  to_plan: { name: 'Local Priority 100GB', price_minor: 8500, currency: 'USD' },
  expires_at: new Date(Date.now() + 300000).toISOString(), ...overrides,
});
const heldReviewAnswer = (review = reviewedOffer()) => ({ ok: true, result: { ...SYNC_RESULT,
  fixed_plan_binding: { state: 'held', reason: 'current_cycle_change_unconfirmed', applied: false, review_confirmation: review } } });

await check('same sync action shows server review; Cancel sends no confirmation and no provider write', async (w, start) => {
  w.onSync = () => heldReviewAnswer();
  const { page } = await start();
  await ready(page);
  await inApp(page, '[data-action="ops.syncLevant"]').click();
  await page.locator('#slrc-modal').waitFor();
  const dialog = await page.locator('#slrc-modal').textContent();
  assert.ok(dialog.includes('1030') && dialog.includes('Local Priority 100GB') && dialog.includes('85.00 USD'));
  assert.ok(!dialog.includes('opaque-server-review-token'), 'token must not be placed in DOM');
  await page.keyboard.press('Escape');
  await until(async () => await page.locator('#slrc-modal').count() === 0);
  assert.equal(w.count('opsProviderSync'), 1);
  assert.ok(w.messages.filter((m) => m.type === 'opsProviderSync').every((m) => !m.reviewedUpgradeConfirmation));
  assert.deepEqual(w.writes(), []);
});

await check('same sync action accepts explicit review once with fresh snapshot and preserves paid provider state', async (w, start) => {
  w.onSync = (m) => m.reviewedUpgradeConfirmation ? { ok: true, result: { ...SYNC_RESULT,
    fixed_plan_binding: { state: 'applied', reason: 'current_cycle_upgrade_reviewed', applied: true } } } : heldReviewAnswer();
  const { page } = await start();
  await ready(page);
  await inApp(page, '[data-action="ops.syncLevant"]').click();
  await page.locator('#slrc-modal').waitFor();
  assert.equal(await page.locator('#slrc-modal .slrc-modal-primary').isDisabled(), true);
  // A hostile page cannot manufacture employee acknowledgement or click.
  await page.locator('#slrc-modal input').evaluate((e) => { e.checked = true; e.dispatchEvent(new Event('change', { bubbles: true })); });
  assert.equal(await page.locator('#slrc-modal .slrc-modal-primary').isDisabled(), true);
  await page.locator('#slrc-modal input').uncheck();
  await page.locator('#slrc-modal input').check();
  await page.locator('#slrc-modal .slrc-modal-primary').click();
  await until(async () => w.count('opsProviderSync') === 2);
  const [first, second] = w.messages.filter((m) => m.type === 'opsProviderSync');
  assert.equal(second.reviewedUpgradeConfirmation, 'opaque-server-review-token');
  assert.notEqual(first.snapshot.client_operation_id, second.snapshot.client_operation_id);
  assert.equal(second.snapshot.service_line.service_line_id, SL);
  assert.deepEqual(w.writes(), [], 'review confirmation is LEVANT-only');
});

await check('review cancels on account navigation without submitting the old confirmation', async (w, start) => {
  w.onSync = () => heldReviewAnswer();
  const { page } = await start();
  await ready(page);
  await inApp(page, '[data-action="ops.syncLevant"]').click();
  await page.locator('#slrc-modal').waitFor();
  await page.evaluate((href) => history.pushState({}, '', href), HOME2);
  await until(async () => await page.locator('#slrc-modal').count() === 0);
  assert.equal(w.count('opsProviderSync'), 1);
  assert.deepEqual(w.writes(), []);
});

await check('uncertain confirmed sync retries identical snapshot and token, without another paid operation', async (w, start) => {
  let confirmed = 0;
  w.onSync = (m) => {
    if (!m.reviewedUpgradeConfirmation) return heldReviewAnswer();
    confirmed++;
    return confirmed === 1 ? { ok: false, error: 'network', retryable: true }
      : { ok: true, result: { ...SYNC_RESULT, fixed_plan_binding: { state: 'applied', reason: 'current_cycle_upgrade_reviewed', applied: true } } };
  };
  const { page } = await start();
  await ready(page);
  await inApp(page, '[data-action="ops.syncLevant"]').click();
  await page.locator('#slrc-modal').waitFor();
  await page.locator('#slrc-modal input').check();
  await page.locator('#slrc-modal .slrc-modal-primary').click();
  await until(async () => w.count('opsProviderSync') === 2);
  await new Promise((r) => setTimeout(r, 2700));
  await inApp(page, '[data-action="ops.syncLevant"]').click();
  await until(async () => w.count('opsProviderSync') === 3);
  const requests = w.messages.filter((m) => m.type === 'opsProviderSync');
  assert.deepEqual(requests[2].snapshot, requests[1].snapshot);
  assert.equal(requests[2].reviewedUpgradeConfirmation, requests[1].reviewedUpgradeConfirmation);
  assert.equal(await page.locator('#slrc-modal').count(), 0);
  assert.deepEqual(w.writes(), []);
});

await check('menu, LEVANT and shortcut pressed together run the action once', async (w, start) => {
  w.delay.opsProviderSync = 1500;
  const { page } = await start();
  await until(async () => !(await inApp(page, '[data-action="ops.syncLevant"]').isDisabled()));
  // LEVANT's button; then, minimized — where the floating menu is drawn —
  // the menu and the shortcut, while the first is still running.
  await inApp(page, '[data-action="ops.syncLevant"]').click();
  await inApp(page, '.topbar .primary').click();
  await inApp(page, '.pill').waitFor();
  await page.locator('#slrc-menu-btn').click();
  await page.locator('#slrc-sync-btn').click({ force: true });
  await blur(page);
  await page.keyboard.press('Alt+Shift+KeyS');
  await until(async () => w.count('opsProviderSync') === 1);
  await new Promise((r) => setTimeout(r, 1800));
  assert.equal(w.count('opsProviderSync'), 1);
  await inApp(page, '.pill').click();
  // A finished account operation is read again, once.
  await until(async () => w.count('opsAccountContext') >= 2);
});

await check('nothing fires while somebody types', async (w, start) => {
  const { page } = await start();
  await ready(page);
  await page.locator('#page-input').focus();
  await page.keyboard.press('Alt+Shift+KeyS');
  await page.keyboard.press('Alt+Shift+KeyP');
  await new Promise((r) => setTimeout(r, 400));
  assert.equal(w.count('opsProviderSync'), 0);
  assert.equal(await page.locator('#slrc-modal').count(), 0);
  // The control: the same key off the field runs.
  await blur(page);
  await page.keyboard.press('Alt+Shift+KeyS');
  await until(async () => w.count('opsProviderSync') === 1);
});

await check('the pause asks first, its dialog ABOVE LEVANT: Escape sends nothing, Confirm sends one stop', async (w, start) => {
  const first = await start();
  await ready(first.page);
  await blur(first.page);
  await first.page.keyboard.press('Alt+Shift+KeyP');
  await first.page.locator('#slrc-modal').waitFor();
  assert.ok((await first.page.locator('#slrc-modal').textContent()).includes(SL));
  // The dialog is what a point on screen lands on, not LEVANT.
  assert.equal(await first.page.evaluate(() => { const r = document.querySelector('#slrc-modal .slrc-modal-primary').getBoundingClientRect(); return document.elementFromPoint(r.x + r.width / 2, r.y + r.height / 2).className; }), 'slrc-modal-btn slrc-modal-primary');
  await first.page.keyboard.press('Alt+Shift+KeyP');
  assert.equal(await first.page.locator('#slrc-modal').count(), 1);
  await first.page.keyboard.press('Escape');
  await until(async () => (await first.page.locator('#slrc-modal').count()) === 0);
  await new Promise((r) => setTimeout(r, 300));
  assert.deepEqual(w.writes(), []);
  assert.equal(w.count('opsReportEvent'), 0, 'a cancelled pause was recorded');
  assert.ok((await toast(first.page)).includes(S.ops_pause_cancelled));
  await first.context.close();

  const w2 = world();
  const second = await open(w2);
  try {
    await ready(second.page);
    await blur(second.page);
    await second.page.keyboard.press('Alt+Shift+KeyP');
    await second.page.locator('#slrc-modal .slrc-modal-primary').click();
    await until(async () => w2.writes().length === 1);
    assert.equal(w2.writes()[0].method, 'DELETE');
    assert.ok(w2.writes()[0].url.startsWith(`/api/webagg/v2/accounts/cancel-service/${SL}`));
    await until(async () => w2.count('opsReportEvent') === 1);
    await new Promise((r) => setTimeout(r, 300));
    assert.equal(w2.writes().length, 1);
  } finally {
    await second.context.close();
  }
});

// ---- «تنفيذ الكل» as evidence a worker reads (0.23.1) --------------------
const executeAllAttr = (page, key) => page.locator('#levant-execute-all-result').getAttribute('data-levant-execute-all-' + key);
const executeAllDone = async (page) => until(async () => (await executeAllAttr(page, 'state')) === 'done', 30000);

await check('Execute All leaves one evidence node naming each step, for a worker to read', async (w, start) => {
  w.autoSync = workerQueue();
  const { page } = await start();
  await ready(page);
  const button = inApp(page, '[data-action="ops.executeAll"]');
  await until(async () => !(await button.isDisabled()));
  await button.click();
  await executeAllDone(page);
  const got = {};
  for (const key of ['billing', 'billing-access', 'data-sharing', 'sync', 'report', 'telegram', 'outcome']) got[key] = await executeAllAttr(page, key);
  assert.deepEqual(got, {
    billing: 'existing', 'billing-access': 'complete', 'data-sharing': 'unchanged', sync: 'ok',
    report: 'built', telegram: 'sent', outcome: 'success',
  });
  // The version is the running extension's own (this harness stubs the manifest
  // call), and the page it began on is kept for the worker to bind it to.
  assert.match(await executeAllAttr(page, 'version'), /^\d+\.\d+\.\d+$/);
  assert.ok((await executeAllAttr(page, 'href')).startsWith('https://'), 'the page the run began on was not kept');
  assert.match(await executeAllAttr(page, 'run'), /^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/);
  assert.ok(Date.parse(await executeAllAttr(page, 'finished-at')) >= Date.parse(await executeAllAttr(page, 'started-at')));
  assert.ok((await executeAllAttr(page, 'sync-text')).length > 0, 'the sync sentence was not kept');
  // Where it ended, beside where it began: the same line, the same page.
  assert.equal(await executeAllAttr(page, 'service-line'), SL);
  assert.equal(await executeAllAttr(page, 'end-service-line'), SL, 'the line the run ended on was not kept');
  assert.equal(await executeAllAttr(page, 'end-href'), await executeAllAttr(page, 'href'));
  assert.equal(await page.locator('#levant-execute-all-result').isHidden(), true, 'the evidence is drawn on the page');
  assert.equal(w.count('opsSendReport'), 1);
  const firstRun = await executeAllAttr(page, 'run');
  // A second run starts clean: no step of the first survives into it. This
  // one stops at a billing conflict, so it never reaches the roles step — a
  // `billing-access` left on the node would be the first run's.
  w.reserve = { ok: true, outcome: 'reserved', billingEmail: 'bg-13-02@shamstar.site', billingAccount: 'bg.13.02', reservationId: 'res-3', expiresAt: new Date(Date.now() + 600000).toISOString() };
  await until(async () => !(await button.isDisabled()), 8000);
  await button.click();
  const dialog = page.locator('#slrc-modal[data-levant-dialog="billing_conflict"]');
  await dialog.waitFor();
  await dialog.locator('[data-levant-choice="cancel"]').click();
  await until(async () => (await executeAllAttr(page, 'run')) !== firstRun, 10000);
  await executeAllDone(page);
  assert.equal(await executeAllAttr(page, 'billing'), 'conflict');
  assert.equal(await executeAllAttr(page, 'billing-access'), null, 'a step of the first run survived into the second');
});

await check('a billing commit an earlier run left pending is never this account\'s billing: no report, named for a worker', async (w, start) => {
  w.autoSync = workerQueue();
  // The record an earlier run wrote before its Starlink write, for ANOTHER
  // device; LEVANT now takes its commit.
  w.storage.opsPendingBillingCommit = {
    reservationId: 'res-earlier', accountNumber: 'OTHERDISH9', billingAccount: 'bg.20', billingEmail: 'bg-20@shamstar.site',
    expiresAt: new Date(Date.now() + 600000).toISOString(), stage: 'starlink_pending',
  };
  w.commit = { ok: true };
  const { page } = await start();
  await ready(page);
  const button = inApp(page, '[data-action="ops.executeAll"]');
  await until(async () => !(await button.isDisabled()));
  await button.click();
  await executeAllDone(page);
  assert.equal(w.count('opsCommitBilling'), 0, 'an unpinned legacy record was committed');
  assert.equal(await executeAllAttr(page, 'billing'), 'failed');
  // Nothing of THIS account's contact was read: no roles, no report claiming it.
  assert.equal(await executeAllAttr(page, 'billing-access'), null);
  assert.ok(!w.writes().some((r) => r.url.startsWith('/api/webagg/v3/accounts/contacts')), 'a contact was written for the recovered record');
  assert.equal(w.count('opsSendReport'), 0, 'a report went out as if this account\'s billing were done');
  assert.equal(await executeAllAttr(page, 'telegram'), 'failed');
  assert.notEqual(await executeAllAttr(page, 'outcome'), 'success');
  // The evidence names no mailbox and no other device.
  const attrs = await page.locator('#levant-execute-all-result').evaluate((el) => [...el.attributes].map((a) => a.value).join(' '));
  assert.ok(!attrs.includes('OTHERDISH9') && !attrs.includes('bg-20'), 'the evidence carries the earlier record');
});

await check('a billing conflict is marked for a worker, and cancelling it writes nothing and ends as a conflict', async (w, start) => {
  w.autoSync = workerQueue();
  // LEVANT holds nothing for the account; Starlink already has bg-13.
  w.reserve = { ok: true, outcome: 'reserved', billingEmail: 'bg-13-02@shamstar.site', billingAccount: 'bg.13.02', reservationId: 'res-2', expiresAt: new Date(Date.now() + 600000).toISOString() };
  const { page } = await start();
  await ready(page);
  const button = inApp(page, '[data-action="ops.executeAll"]');
  await until(async () => !(await button.isDisabled()));
  await button.click();
  const dialog = page.locator('#slrc-modal[data-levant-dialog="billing_conflict"]');
  await dialog.waitFor();
  assert.equal(await dialog.getAttribute('data-levant-dialog-reason'), 'levent_missing_assignment');
  assert.equal(await dialog.locator('[data-levant-choice]').count(), 3);
  await dialog.locator('[data-levant-choice="cancel"]').click();
  await executeAllDone(page);
  assert.equal(await executeAllAttr(page, 'billing'), 'conflict');
  assert.equal(await executeAllAttr(page, 'billing-reason'), 'levent_missing_assignment');
  assert.equal(await executeAllAttr(page, 'outcome'), 'partial');
  assert.equal(await executeAllAttr(page, 'telegram'), 'failed');
  assert.equal(w.count('opsReleaseBilling'), 1, 'the slot was not given back');
  assert.ok(!w.writes().some((r) => r.url.startsWith('/api/webagg/v3/accounts/contacts')), 'a contact was written on a conflict');
});

// ---- One billing flow (2026-11-20): M1864, through the real page fetches ----
const wrongDayM1864 = (w) => {
  // Billing day 13 here (the fixture's account); the old contact serves day 17.
  w.contacts = [
    { subjectId: 'old-17', email: 'bg-17@shamstar.site', roles: [1004], customRoles: [] },
    { subjectId: 'owner-1', email: 'owner@example.test', roles: [1001], customRoles: [] },
  ];
  w.reserve = { ok: true, outcome: 'already_assigned', billingEmail: 'bg-13-01@shamstar.site', billingAccount: 'bg.13.01', reservationId: null, expiresAt: null };
};
const contactWrites = (w) => w.writes().filter((r) => r.url.startsWith('/api/webagg/v3/accounts/contacts')).map((r) => r.method + ' ' + r.url);
const billingEvents = (w) => w.messages.filter((m) => m.type === 'opsReportEvent' && String(m.event && m.event.operation).startsWith('billing_contact'))
  .map((m) => m.event.operation + ':' + m.event.result);

await check('M1864: «مزامنة LEVANT» replaces a wrong-day billing contact — create, both roles, delete only the old one, then sync; the stuck journal no longer blocks it', async (w, start) => {
  wrongDayM1864(w);
  // What the earlier 412 left in the employee's browser: it used to answer
  // every Sync «أُرسل طلب … غير محسوم» although nothing was sent.
  w.storage.opsPendingBillingReplacement = { operationId: '11111111-1111-4111-8111-111111111111', version: 1, approved: true, account: ACC,
    old: { email: 'bg-17@shamstar.site', subjectId: 'old-17', roles: [1004], customRoles: [] }, targetEmail: 'bg-13-01@shamstar.site',
    allocationOutcome: 'already_assigned', reservationId: null, expiresAt: null, stage: 'create_refused', createAnswer: 'refused' };
  let seenBySync = null;
  w.onSync = () => { seenBySync = structuredClone(w.contacts); return null; };
  const { page } = await start();
  await ready(page);
  await inApp(page, '[data-action="ops.syncLevant"]').click();
  await until(async () => w.count('opsProviderSync') === 1, 12000);
  await until(async () => (await toast(page)).includes('bg-13-01@shamstar.site'), 8000);
  assert.deepEqual(contactWrites(w), [
    'POST /api/webagg/v3/accounts/contacts',
    'PUT /api/webagg/v3/accounts/contacts/new-2/access',
    'DELETE /api/webagg/v3/accounts/contacts/old-17',
  ]);
  assert.deepEqual(w.contacts.map((c) => [c.email, c.roles]), [['owner@example.test', [1001]], ['bg-13-01@shamstar.site', [1004, 1002]]]);
  // LEVANT read Starlink AFTER the replacement, so it records the new contact.
  assert.deepEqual(seenBySync.map((c) => c.email).sort(), ['bg-13-01@shamstar.site', 'owner@example.test']);
  const text = await toast(page);
  assert.ok(text.includes('bg-17@shamstar.site') && text.includes(S.ops_billing_flow_replaced.slice(0, 12)), text);
  assert.ok(!text.includes('أُرسل طلب إضافة صلاحية'), text);
  assert.equal(w.storage.opsPendingBillingReplacement, undefined, 'the stuck journal was not settled');
  assert.deepEqual(Object.keys(w.storage).filter((k) => k.startsWith('opsBillingCreateGuard:')), []);
  await until(async () => billingEvents(w).includes('billing_contact_replace:success'), 6000);
  assert.ok(billingEvents(w).includes('billing_contact_create:success'), billingEvents(w).join());
  assert.equal(w.count('opsReleaseBilling'), 0, 'an existing assignment holds no slot to give back');
});

await check('M1864 with Starlink\'s MFA on the create: nothing deleted, told to use Starlink\'s own verification; after the person adds it there, the next Sync completes without a second POST', async (w, start) => {
  wrongDayM1864(w);
  w.contactRefusal = 'POST';
  const { page } = await start();
  await ready(page);
  await inApp(page, '[data-action="ops.syncLevant"]').click();
  await until(async () => w.count('opsProviderSync') === 1, 12000);
  await until(async () => (await toast(page)).includes('MFA'), 8000);
  assert.deepEqual(contactWrites(w), ['POST /api/webagg/v3/accounts/contacts']);
  assert.deepEqual(w.contacts.map((c) => c.subjectId), ['old-17', 'owner-1'], 'a contact changed although the create was refused');
  assert.deepEqual(Object.keys(w.storage).filter((k) => k.startsWith('opsBillingCreateGuard:')), [], 'a refused create left a guard');
  // The person adds the mailbox in Starlink, through Starlink's own prompt.
  w.contacts.push({ subjectId: 'manual-1', email: 'bg-13-01@shamstar.site', roles: [1004], customRoles: [] });
  w.contactRefusal = null;
  const sync = inApp(page, '[data-action="ops.syncLevant"]');
  await until(async () => !(await sync.isDisabled()), 15000);
  await sync.click();
  await until(async () => w.count('opsProviderSync') === 2, 12000);
  assert.deepEqual(contactWrites(w), [
    'POST /api/webagg/v3/accounts/contacts',
    'PUT /api/webagg/v3/accounts/contacts/manual-1/access',
    'DELETE /api/webagg/v3/accounts/contacts/old-17',
  ]);
});

await check('M1864 through «تنفيذ الكل»: the same flow, evidence `replaced`, and the report goes', async (w, start) => {
  w.autoSync = workerQueue();
  wrongDayM1864(w);
  const { page } = await start();
  await ready(page);
  const button = inApp(page, '[data-action="ops.executeAll"]');
  await until(async () => !(await button.isDisabled()));
  await button.click();
  await executeAllDone(page);
  assert.equal(await page.locator('#slrc-modal').count(), 0, 'a wrong-day mailbox reached the conflict dialog');
  assert.equal(await executeAllAttr(page, 'billing'), 'replaced');
  assert.deepEqual(w.contacts.map((c) => c.email).sort(), ['bg-13-01@shamstar.site', 'owner@example.test']);
  assert.equal(w.count('opsSendReport'), 1);
});

await check('an account LEVANT does not know cannot be written to from any surface', async (w, start) => {
  w.levant = () => ({ ok: false, error: 'account_not_matched', message: 'x' });
  const { page } = await start();
  await until(async () => (await inApp(page, '.chips').textContent()).includes(S.overlay_state_unmatched));
  for (const id of ['ops.executeAll', 'ops.billingContact']) {
    const button = inApp(page, `[data-action="${id}"]`);
    await until(async () => (await button.textContent()).includes(S.overlay_reason_account_not_matched));
    assert.equal(await button.isDisabled(), true, id);
  }
  assert.equal(await inApp(page, '[data-action="ops.syncLevant"]').isDisabled(), false);
  await blur(page);
  await page.keyboard.press('Alt+Shift+KeyX');
  await until(async () => (await toast(page)).includes(S.overlay_reason_account_not_matched));
  assert.deepEqual(w.writes(), []);
  assert.equal(w.count('opsReserveBilling'), 0);
  assert.equal(w.count('opsSendReport'), 0);
});

await check('LEVANT down, or the worker asleep, leaves Starlink\'s values and decides nothing', async (w, start) => {
  w.throwFor.add('opsAccountContext');
  const { page } = await start();
  await until(async () => (await inApp(page, '.chips').textContent()).includes(S.overlay_state_unavailable));
  assert.ok((await lineText(page)).includes('4PBA068083778CT'), 'Starlink\'s own values disappeared');
  await until(async () => !(await inApp(page, '[data-action="ops.billingContact"]').isDisabled()));
  // And Starlink itself is one click away.
  await inApp(page, '.topbar .primary').click();
  await page.locator('#page-input').fill('ok');
});

await check('an orphaned script (the extension reloaded) starts nothing and says so', async (w, start) => {
  const { page } = await start();
  await ready(page);
  await page.evaluate(() => { window.chrome.runtime.id = undefined; });
  await blur(page);
  await page.keyboard.press('Alt+Shift+KeyS');
  await until(async () => (await toast(page)).includes(S.act_refused_orphaned));
  assert.equal(w.count('opsProviderSync'), 0);
});

await check('a page script cannot press for the employee: forged keys and scripted clicks do nothing', async (w, start) => {
  const { page } = await start();
  await ready(page);
  const reads = w.count('opsAccountContext');
  await page.evaluate(() => {
    for (const code of ['KeyP', 'KeyS', 'KeyX', 'KeyD', 'KeyC', 'KeyL']) {
      window.dispatchEvent(new KeyboardEvent('keydown', { code, key: code.slice(3).toLowerCase(), altKey: true, shiftKey: true, bubbles: true }));
    }
    for (const id of ['slrc-pause-btn', 'slrc-sync-btn', 'slrc-all-btn', 'slrc-ds-btn', 'slrc-add-btn', 'slrc-logout-btn']) {
      document.getElementById(id).click();
    }
  });
  await new Promise((r) => setTimeout(r, 400));
  assert.equal(await page.locator('#slrc-modal').count(), 0);
  assert.equal(await inApp(page, '.app').count(), 1, 'a forged key minimized LEVANT');
  assert.deepEqual(w.writes(), []);
  for (const type of ['opsProviderSync', 'opsReserveBilling', 'opsReportEvent']) assert.equal(w.count(type), 0, type);
  assert.equal(w.count('opsAccountContext'), reads);

  await blur(page);
  await page.keyboard.press('Alt+Shift+KeyP');
  await page.locator('#slrc-modal').waitFor();
  await page.evaluate(() => document.querySelector('#slrc-modal .slrc-modal-primary').click());
  await new Promise((r) => setTimeout(r, 300));
  assert.equal(await page.locator('#slrc-modal').count(), 1, 'a scripted click confirmed the stop');
  assert.deepEqual(w.writes(), []);
});

await check('a host the page planted is replaced, never doubled', async (w, start) => {
  const { page } = await start(HOME, {
    prepare: () => { const fake = document.createElement('div'); fake.id = 'levant-overlay-host'; fake.textContent = 'fake'; document.body.appendChild(fake); },
  });
  assert.equal(await page.locator('#levant-overlay-host').count(), 1);
  assert.equal(await host(page).evaluate((el) => el.textContent), '');
  assert.equal(await inApp(page, '.app').count(), 1);
});

await check('the options page records, refuses a duplicate, disables, switches off and resets — in its own key', async (w) => {
  const context = await browser.newContext();
  try {
    await context.exposeFunction('__levantWorker', (message) => w.worker(message));
    await context.exposeFunction('__levantStorageGet', (keys) => {
      const list = Array.isArray(keys) ? keys : [keys];
      return Object.fromEntries(list.filter((k) => k in w.storage).map((k) => [k, w.storage[k]]));
    });
    await context.exposeFunction('__levantStorageSet', (items) => { Object.assign(w.storage, items); });
  await context.exposeFunction('__levantStorageRemove', (keys) => { for (const k of Array.isArray(keys) ? keys : [keys]) delete w.storage[k]; });
    await context.addInitScript(STUB);
    await context.route('https://options.test/**', (route) => {
      const file = new URL(route.request().url()).pathname.slice(1);
      const type = file.endsWith('.html') ? 'text/html' : file.endsWith('.css') ? 'text/css' : 'application/javascript';
      return route.fulfill({ contentType: type, body: readFileSync(path.join(dir, file)) });
    });
    w.storage.apiToken = 'never-touched';
    w.storage.levantShortcutSettings = { version: 1, enabled: true, bindings: { 'ops.planChange': 'Alt+Shift+KeyQ' } };
    const page = await context.newPage();
    const errors = [];
    page.on('pageerror', (e) => errors.push(e.message));
    await page.goto('https://options.test/options.html');
    const rows = page.locator('#shortcuts-rows tr');
    await rows.first().waitFor();
    const row = (label) => page.locator('#shortcuts-rows tr', { hasText: label });
    // The retired plan action cannot be assigned a new shortcut; logout is ineligible.
    assert.equal(await rows.count(), 14, 'every eligible action is listed, and logout is not');
    assert.equal(await row(S.act_logout).count(), 0);
    assert.equal(await row(S.act_plan_change).count(), 0);

    await row(S.act_pause).getByRole('button', { name: new RegExp(S.options_shortcuts_change) }).click();
    await page.keyboard.press('Alt+Shift+KeyS');
    await until(async () => (await page.locator('#shortcuts-status').textContent()).includes(S.ops_sync_button));
    assert.deepEqual(w.storage.levantShortcutSettings, { version: 1, enabled: true, bindings: { 'ops.planChange': 'Alt+Shift+KeyQ' } }, 'a refused duplicate must not write settings');

    await row(S.act_pause).getByRole('button', { name: new RegExp(S.options_shortcuts_change) }).click();
    await page.keyboard.press('Shift+Alt+KeyO');
    await until(async () => w.storage.levantShortcutSettings && w.storage.levantShortcutSettings.bindings['ops.pause'] === 'Alt+Shift+KeyO');
    assert.equal(w.storage.levantShortcutSettings.version, 1);
    assert.equal(w.storage.levantShortcutSettings.bindings['ops.planChange'], undefined, 'saving drops the retired binding');

    await row(S.act_data_sharing).getByRole('button', { name: new RegExp(S.options_shortcuts_clear) }).click();
    await until(async () => w.storage.levantShortcutSettings.bindings['ops.dataSharing'] === null);
    await page.locator('#shortcuts-enabled').uncheck();
    await until(async () => w.storage.levantShortcutSettings.enabled === false);
    await page.locator('#shortcuts-reset').click();
    await until(async () => w.storage.levantShortcutSettings.enabled === true && w.storage.levantShortcutSettings.bindings['ops.pause'] === 'Alt+Shift+KeyP');
    assert.equal(w.storage.levantShortcutSettings.bindings['ops.dataSharing'], 'Alt+Shift+KeyD');

    assert.equal(w.storage.apiToken, 'never-touched');
    assert.ok(!JSON.stringify(w.storage.levantShortcutSettings).includes('never-touched'));
    assert.deepEqual(errors, []);
  } finally {
    await context.close();
  }
});

// 0.13.0 — «تقرير الجرد»: the Hermes result node names its account and the
// page it was produced on, and is invalidated the moment the page navigates,
// so account A's report is never read as account B's. (Roam and tickets are
// not mocked here, so the outcome is `partial` — that is fine; the node still
// carries the account, the href and the JSON, which is what Hermes reads.)
await check('inventory report: node names its account, and goes stale on navigation (A→B)', async (w, start) => {
  const { page } = await start();
  await ready(page);
  await button(page, 'ops.inventoryReport').click();
  const node = page.locator('#levant-inventory-result');
  await until(async () => { const s = await node.getAttribute('data-levant-inventory-state'); return s !== null && s !== 'running'; });
  const state = await node.getAttribute('data-levant-inventory-state');
  assert.ok(['complete', 'partial'].includes(state), `a terminal state, got ${state}`);
  assert.equal(await node.getAttribute('data-levant-inventory-account'), ACC, 'the node names the account it is about');
  const json = await page.locator('#levant-inventory-result [data-levant-inventory-json]').textContent();
  assert.ok(json.includes('"report_version"') && json.includes(ACC), 'the JSON is present for Hermes and is this account\'s');

  // Navigate A → B. The persisted report must not be read as the new page's.
  await page.evaluate((href) => history.pushState({}, '', href), HOME2);
  await until(async () => (await node.getAttribute('data-levant-inventory-state')) === 'stale');
  assert.equal((await page.locator('#levant-inventory-result [data-levant-inventory-json]').textContent()).trim(), '', 'the stale report JSON was not cleared');

  // A refused / absent click leaves it stale — never a stale "complete" again.
  await page.evaluate(() => history.pushState({}, '', 'https://starlink.com/account/home?switched=3'));
  await new Promise((r) => setTimeout(r, 50));
  assert.equal(await node.getAttribute('data-levant-inventory-state'), 'stale', 'a bare navigation revived a stale report');
});

// 0.13.0 — a route change WHILE the report is still running must not yield a
// `complete` result bound to the new page, even when the account is unchanged.
await check('inventory report: a navigation DURING the run produces no complete result for the new page', async (w, start) => {
  const { page } = await start();
  await ready(page);
  // Stall mid-collection (after the lines, before the account re-check).
  w.apiDelay['/api/accounts/v1/accounts/customer-details/obligations'] = 700;
  await button(page, 'ops.inventoryReport').click();
  const node = page.locator('#levant-inventory-result');
  await until(async () => (await node.getAttribute('data-levant-inventory-state')) === 'running');
  // Navigate while the reads are in flight (same account, different page).
  await page.evaluate(() => history.pushState({}, '', 'https://starlink.com/account/home?switched=9'));
  await until(async () => (await node.getAttribute('data-levant-inventory-state')) !== 'running', 6000);
  assert.equal(await node.getAttribute('data-levant-inventory-state'), 'stale', 'a report collected across a navigation was marked complete');
  assert.equal((await page.locator('#levant-inventory-result [data-levant-inventory-json]').textContent()).trim(), '', 'a report collected across a navigation was presented as the new page\'s');
});

// 0.14.0 — «تشخيص الحساب»: a source the collector read with a 200 it could not
// understand (`unreadable`) must make the result PARTIAL. diagnosticsOutcome
// counted only error/unavailable, so an unreadable-only report showed complete.
await check('diagnostics: an unreadable source makes the result partial, never a clean complete', async (w, start) => {
  const { page } = await start();
  await ready(page);
  // Obligations answers 200 with a body the parser cannot read (not an array).
  w.obligations = { malformed: true };
  await button(page, 'ops.diagnostics').click();
  const node = page.locator('#levant-diagnostics-result');
  await until(async () => { const s = await node.getAttribute('data-levant-diagnostics-state'); return s !== null && s !== 'running'; });
  const json = JSON.parse(await page.locator('#levant-diagnostics-result [data-levant-diagnostics-json]').textContent());
  const statuses = Object.values(json.sources || {});
  // The malformed obligations is the ONLY bad source, so a `partial` result is
  // attributable to `unreadable` alone — which is exactly the regression.
  assert.ok(statuses.includes('unreadable'), 'the malformed obligations was not marked unreadable');
  assert.ok(!statuses.includes('error') && !statuses.includes('unavailable'), 'another source was bad — the test no longer isolates unreadable');
  assert.equal(await node.getAttribute('data-levant-diagnostics-state'), 'partial', 'an unreadable source was presented as a complete diagnostic');
  assert.equal(await node.getAttribute('data-levant-diagnostics-account'), ACC, 'the node names the account it is about');
});

// 0.14.1 — the diagnostics result panel can be dismissed: the close button
// removes the fixed node, and a later run re-creates it.
await check('diagnostics: the close button dismisses the result panel, and a re-run brings it back', async (w, start) => {
  const { page } = await start();
  await ready(page);
  await button(page, 'ops.diagnostics').click();
  const node = page.locator('#levant-diagnostics-result');
  await until(async () => { const s = await node.getAttribute('data-levant-diagnostics-state'); return s !== null && s !== 'running'; });
  assert.equal(await node.count(), 1, 'the result panel was not shown');
  await page.locator('#levant-diagnostics-result [data-levant-diagnostics-close]').click();
  await until(async () => (await node.count()) === 0);
  assert.equal(await node.count(), 0, 'the close button did not remove the panel');
  // A second run re-creates the panel — dismissing is not permanent.
  await button(page, 'ops.diagnostics').click();
  await until(async () => (await node.count()) === 1 && (await node.getAttribute('data-levant-diagnostics-state')) !== 'running');
  assert.equal(await node.count(), 1, 'a re-run did not bring the panel back');
});

// 0.13.1 — a Starlink request that never answers. 0.13.0 waited on every
// read with no bound: a request a freshly signed-in session never answered held
// the first read (every account action disabled, «Starlink still loading»), the
// report never started, and the sign-out waited on its session DELETE — until
// the socket gave up minutes later (Hermes inventory 258 and 260, 2026-10-26).
await check('a Starlink read that never answers is abandoned and read again: the page fills', async (w, start) => {
  let lists = 0;
  w.stall = (method, url) => method === 'GET' && url.startsWith('/api/webagg/v2/accounts/service-lines') && lists++ === 0;
  const { page } = await start();
  await until(async () => (await lineText(page)).includes('4PBA068083778CT'), 25000);
  assert.ok(lists >= 2, 'the read that never answered was never read again');
  assert.ok((await inApp(page, '.chips').textContent()).includes(S.overlay_starlink_ok));
});

await check('the inventory report ends when a Starlink read never answers — it is never left running', async (w, start) => {
  const { page } = await start();
  await ready(page);
  let lookups = 0;
  w.stall = (method, url) => method === 'GET' && url.startsWith('/api/accounts/v2/accounts?limit=2') && lookups++ === 0;
  await button(page, 'ops.inventoryReport').click();
  const node = page.locator('#levant-inventory-result');
  await until(async () => (await node.count()) === 1 && (await node.getAttribute('data-levant-inventory-state')) !== 'running', 25000);
  assert.ok(lookups >= 1, 'the account lookup was never asked');
  // An account nobody could confirm withholds the report; it never completes.
  assert.equal(await node.getAttribute('data-levant-inventory-state'), 'error');
});

// Navigating is all this proves: whether the session ended is what the page
// then shows, and a caller (Hermes) checks for the sign-in step itself.
await check('sign-out still navigates to /account/home when Starlink never answers its session DELETE', async (w, start) => {
  const { page } = await start();
  await ready(page);
  w.stall = (method, url) => method === 'DELETE' && url.startsWith('/api/auth/v1/session');
  const homes = () => w.requests.filter((r) => r.document && r.url === '/account/home').length;
  const before = homes();
  await inApp(page, '.more-trigger').click();
  await inApp(page, '.more-item[data-action="starlink.logout"]').click();
  await until(async () => homes() > before, 15000);
  assert.equal(w.requests.filter((r) => r.method === 'DELETE' && r.url.startsWith('/api/auth/v1/session')).length, 1, 'the session DELETE was not sent once');
});

await browser.close();

if (failures.length > 0) {
  console.error(`\n${failures.length} browser case(s) failed`);
  process.exit(1);
}

console.log(`\n${passed} cases passed`);
