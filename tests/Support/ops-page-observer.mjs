/*
 * `inject.js`, executed in a fake Starlink page.
 *
 * The file runs in the page's own world and wraps the page's fetch and
 * XMLHttpRequest, so a mistake in it breaks Starlink for the employee or
 * leaks what the page carries. Pinned here, by running it:
 *
 *  - only the allow-listed routes are observed, over fetch AND XHR, and only
 *    on Starlink's own origin;
 *  - a change-options read (0.10.7) is kept in memory as each product's id and
 *    Starlink's own `isStandby`, bounded, per line — and only the one boolean
 *    for an updated product ever leaves the page world;
 *  - a posted fact carries identifiers, the status, `isValid`, codes,
 *    `isImmediate` and `schedule` — never a header, a cookie, a body or a
 *    response;
 *  - the page still reads its own response, and every request passes through
 *    exactly once: the observer never sends one of its own;
 *  - the login accelerator still works.
 *
 * Called by `UnifiedExtensionPackageTest`, which fails if this exits non-zero.
 *
 * argv: <path to the extension directory>
 */

import { strict as assert } from 'node:assert';
import { readFileSync } from 'node:fs';
import path from 'node:path';
import { pathToFileURL } from 'node:url';
import vm from 'node:vm';

const dir = process.argv[2];
const source = readFileSync(path.join(dir, 'inject.js'), 'utf8');
// What the content script makes of a posted fact — so a sequence can be
// followed from the page's requests to the operation LEVANT records.
await import(pathToFileURL(path.join(dir, 'ops/operation-events.js')).href);
const EVENTS = globalThis.OPS_OPERATION_EVENTS;
await import(pathToFileURL(path.join(dir, 'ops/post-operation-sync.js')).href);
const POST_SYNC = globalThis.OPS_POST_SYNC;

const ORIGIN = 'https://starlink.com';
const SL = 'SL-DF-9862000-72';
const REF = 'afd84301-5c2e-4f7a-9d1b-2a6c0e9f4b11';
const UNLIMITED = 'cy-consumer-subscription-mini-mobile-regional-increased-0526';
const SECRET = 'SECRET-7f3a9c';

const tick = () => new Promise((r) => setTimeout(r, 5));

/** A fresh page with inject.js loaded, and the fakes that record what happened. */
function page(routes = {}) {
  const posted = [];
  const sent = [];
  const replaced = [];
  const storage = new Map();
  let nativePromise;

  const answer = (method, url) => {
    const key = `${method} ${new URL(url, ORIGIN).pathname}`;
    const hit = routes[key] || { status: 200, body: { ok: true } };
    return hit;
  };

  const fetch = (input, init) => {
    const url = typeof input === 'string' ? input : input.url;
    const method = ((init && init.method) || (typeof input === 'string' ? 'GET' : input.method) || 'GET').toUpperCase();
    sent.push({ via: 'fetch', method, url });
    const hit = answer(method, url);
    nativePromise = Promise.resolve(new Response(JSON.stringify(hit.body), { status: hit.status }));
    return nativePromise;
  };

  class FakeXHR {
    constructor() {
      this.listeners = {};
      this.status = 0;
      this.responseType = '';
      this.responseText = '';
    }
    open(method, url) { this.method = String(method).toUpperCase(); this.url = url; }
    setRequestHeader() {}
    addEventListener(type, fn) { (this.listeners[type] = this.listeners[type] || []).push(fn); }
    send() {
      sent.push({ via: 'xhr', method: this.method, url: this.url });
      const hit = answer(this.method, this.url);
      this.status = hit.status;
      this.responseText = JSON.stringify(hit.body);
      setTimeout(() => (this.listeners.loadend || []).forEach((fn) => fn.call(this)), 0);
    }
  }

  const context = {
    Request, Response, URL, JSON, Promise, Map, Object, Array, String, Number, Date, setTimeout, clearTimeout, TextDecoder, TextEncoder,
    fetch,
    XMLHttpRequest: FakeXHR,
    sessionStorage: { setItem: (k, v) => storage.set(k, v), getItem: (k) => storage.get(k) ?? null },
    location: { origin: ORIGIN, href: `${ORIGIN}/auth/login`, replace: (to) => replaced.push(to) },
    postMessage: (data, origin) => posted.push({ data: JSON.parse(JSON.stringify(data)), origin }),
  };
  context.window = context;
  vm.createContext(context);
  vm.runInContext(source, context);

  return { window: context, posted, sent, replaced, storage, nativePromise: () => nativePromise };
}

const lineRead = (active, productId = UNLIMITED) => ({
  status: 200,
  body: {
    content: {
      accountReferenceId: 'ACC-DF-1111000-46',
      subscription: { subscriptionReferenceId: REF, productId, active, isStandby: false, isPaused: false, isSuspended: false },
      billingSecret: SECRET,
    },
  },
});

const PROVEN = { status: 200, body: { errors: [], warnings: [], information: [], isValid: true, secret: SECRET } };

const SERVICE_LINE_PATH = `/api/webagg/v2/accounts/service-line/${SL}`;
const CANCEL_PATH = `/api/webagg/v2/accounts/cancel-service/${SL}`;
const UPDATE_PATH = `/api/webagg/v1/public/subscriptions/line/${REF}/product/${UNLIMITED}/update`;

const failures = [];
let passed = 0;

async function check(name, fn) {
  try {
    await fn();
    passed++;
    console.log(`  ok   ${name}`);
  } catch (e) {
    failures.push(name);
    console.log(`  FAIL ${name}: ${e.message}`);
  }
}

const XHR_SEND = (p, method, url, body) => {
  const xhr = new p.window.XMLHttpRequest();
  xhr.open(method, url);
  xhr.setRequestHeader('Authorization', `Bearer ${SECRET}`);
  xhr.send(body);
  return xhr;
};

// ---- 1. the proven reactivation, by fetch ------------------------------------------

await check('a same-product update on a line read inactive posts the facts with the before-state', async () => {
  const p = page({ [`GET ${SERVICE_LINE_PATH}`]: lineRead(false), [`POST ${UPDATE_PATH}`]: PROVEN });

  await p.window.fetch(SERVICE_LINE_PATH);
  await tick();
  assert.equal(p.posted.length, 0, 'a read was reported');

  const res = await p.window.fetch(`${UPDATE_PATH}?schedule=false`, {
    method: 'POST',
    headers: { 'Content-Type': 'application/json', Authorization: `Bearer ${SECRET}`, Cookie: `s=${SECRET}` },
    body: '{}',
  });
  await tick();

  assert.equal(p.posted.length, 1);
  assert.equal(p.posted[0].origin, ORIGIN);
  assert.deepEqual(p.posted[0].data, {
    source: 'slrc-observer',
    v: 1,
    kind: 'product_update',
    reference: REF,
    productId: UNLIMITED,
    schedule: 'false',
    // No change-options read for this line: Starlink's word on the target is unknown.
    targetIsStandby: null,
    before: { serviceLineId: SL, active: false, isStandby: false, productId: UNLIMITED },
    httpStatus: 200,
    accepted: true,
    errorCodes: [],
  });

  // The page still reads its own answer.
  assert.equal((await res.json()).isValid, true);
});

await check('an accepted update forgets the before-state: the next one is unclassifiable', async () => {
  const p = page({ [`GET ${SERVICE_LINE_PATH}`]: lineRead(false), [`POST ${UPDATE_PATH}`]: PROVEN });
  await p.window.fetch(SERVICE_LINE_PATH);
  await p.window.fetch(`${UPDATE_PATH}?schedule=false`, { method: 'POST', body: '{}' });
  await p.window.fetch(`${UPDATE_PATH}?schedule=false`, { method: 'POST', body: '{}' });
  await tick();

  assert.equal(p.posted.length, 2);
  assert.equal(p.posted[1].data.before, null);
});

await check('a refused update is reported refused, with codes only', async () => {
  const p = page({ [`POST ${UPDATE_PATH}`]: { status: 400, body: { errors: [{ errorCode: 'PLAN_NOT_ALLOWED', message: SECRET }], isValid: false } } });
  await p.window.fetch(`${UPDATE_PATH}?schedule=true`, { method: 'POST', body: '{}' });
  await tick();

  assert.equal(p.posted[0].data.accepted, false);
  assert.equal(p.posted[0].data.schedule, 'true');
  assert.deepEqual(p.posted[0].data.errorCodes, ['PLAN_NOT_ALLOWED']);
});

// ---- 2. the pause, by fetch and by XHR ----------------------------------------------

await check('a pause by fetch posts isImmediate and nothing else from the body', async () => {
  const p = page({ [`DELETE ${CANCEL_PATH}`]: { status: 200, body: { content: '2026-10-26T00:00:00+00:00', isValid: true } } });
  await p.window.fetch(`${CANCEL_PATH}?returnEquipment=false`, {
    method: 'DELETE',
    body: JSON.stringify({ isImmediate: true, reasonForCancellation: SECRET, reasonForCancellationKey: 'LCL_X' }),
  });
  await tick();

  assert.deepEqual(p.posted[0].data, {
    source: 'slrc-observer', v: 1, kind: 'cancel_service', serviceLineId: SL,
    isImmediate: true, effectiveAt: '2026-10-26T00:00:00+00:00', httpStatus: 200, accepted: true, errorCodes: [],
  });
});

await check('a pause by XHR is observed the same way', async () => {
  const p = page({ [`DELETE ${CANCEL_PATH}`]: { status: 200, body: { content: '2026-10-26', isValid: true } } });
  XHR_SEND(p, 'DELETE', `${CANCEL_PATH}?returnEquipment=false`, JSON.stringify({ isImmediate: false, reasonForCancellation: SECRET }));
  await tick();

  assert.equal(p.posted.length, 1);
  assert.equal(p.posted[0].data.kind, 'cancel_service');
  assert.equal(p.posted[0].data.isImmediate, false);
});

await check('a reactivation by XHR carries the before-state read by XHR', async () => {
  const p = page({ [`GET ${SERVICE_LINE_PATH}`]: lineRead(false), [`POST ${UPDATE_PATH}`]: PROVEN });
  XHR_SEND(p, 'GET', SERVICE_LINE_PATH);
  await tick();
  XHR_SEND(p, 'POST', `${UPDATE_PATH}?schedule=false`, '{}');
  await tick();

  assert.equal(p.posted.length, 1);
  assert.deepEqual(p.posted[0].data.before, { serviceLineId: SL, active: false, isStandby: false, productId: UNLIMITED });
});

await check('a refused pause is reported refused', async () => {
  const p = page({ [`DELETE ${CANCEL_PATH}`]: { status: 403, body: { errors: [{ errorCode: 'MFA_PROTECTED_ENDPOINT' }], isValid: false } } });
  await p.window.fetch(CANCEL_PATH, { method: 'DELETE', body: '{}' });
  await tick();

  assert.equal(p.posted[0].data.accepted, false);
  assert.deepEqual(p.posted[0].data.errorCodes, ['MFA_PROTECTED_ENDPOINT']);
});

// ---- 3. nothing else ----------------------------------------------------------------

await check('nothing off the allow-list is observed, by either transport', async () => {
  const p = page();
  const other = [
    ['POST', '/api/webagg/v3/accounts/contacts'],
    ['PUT', '/api/accounts/v1/accounts/data-sharing-preference'],
    ['GET', '/api/webagg/v1/payment-method'],
    ['POST', `/api/webagg/v1/public/subscriptions/line/${REF}/resume`],
    ['PUT', `https://evil.example/api/webagg/v1/public/subscriptions/line/${REF}/resume`],
    ['PUT', `/api/webagg/v1/public/subscriptions/line/${REF}/resume/extra`],
    ['GET', `/api/webagg/v2/accounts/cancel-service/${SL}`],
    ['POST', `/api/webagg/v2/accounts/service-line/${SL}`],
    ['DELETE', `https://evil.example/api/webagg/v2/accounts/cancel-service/${SL}`],
    ['POST', `https://evil.example${UPDATE_PATH}`],
    // change-options: a GET on Starlink's origin only, and only the line route.
    ['POST', `/api/webagg/v1/public/subscriptions/change-options/${SL}`],
    ['GET', `https://evil.example/api/webagg/v1/public/subscriptions/change-options/${SL}`],
    ['GET', `/api/webagg/v1/public/subscriptions/change-options/${SL}/extra`],
    ['GET', '/api/webagg/v1/public/subscriptions/change-options/not-a-line'],
  ];
  for (const [method, url] of other) {
    await p.window.fetch(url, { method, body: '{}' });
    XHR_SEND(p, method, url, '{}');
  }
  await tick();

  assert.equal(p.posted.length, 0, JSON.stringify(p.posted));
  // The control: every request still went through, once.
  assert.equal(p.sent.length, other.length * 2);
});

await check('no posted fact carries a header, a cookie, a body or a response', async () => {
  const p = page({
    [`GET ${SERVICE_LINE_PATH}`]: lineRead(false),
    [`POST ${UPDATE_PATH}`]: PROVEN,
    [`DELETE ${CANCEL_PATH}`]: { status: 200, body: { content: SECRET, isValid: true } },
  });
  const headers = { Authorization: `Bearer ${SECRET}`, Cookie: `s=${SECRET}`, 'X-CSRF': SECRET };
  await p.window.fetch(SERVICE_LINE_PATH, { headers });
  await p.window.fetch(`${UPDATE_PATH}?schedule=false`, { method: 'POST', headers, body: JSON.stringify({ secret: SECRET }) });
  await p.window.fetch(CANCEL_PATH, { method: 'DELETE', headers, body: JSON.stringify({ isImmediate: false, reasonForCancellation: SECRET }) });
  await tick();

  assert.equal(p.posted.length, 2);
  assert.ok(!JSON.stringify(p.posted).includes(SECRET), 'a secret reached a posted fact');
});

await check('the observer sends no request of its own', async () => {
  const p = page({ [`GET ${SERVICE_LINE_PATH}`]: lineRead(false), [`POST ${UPDATE_PATH}`]: PROVEN });
  await p.window.fetch(SERVICE_LINE_PATH);
  await p.window.fetch(`${UPDATE_PATH}?schedule=false`, { method: 'POST', body: '{}' });
  XHR_SEND(p, 'DELETE', CANCEL_PATH, '{}');
  await tick();

  assert.equal(p.sent.length, 3);
});

await check('a Request object passes through and is observed by its own method', async () => {
  const p = page({ [`DELETE ${CANCEL_PATH}`]: { status: 200, body: { isValid: true } } });
  await p.window.fetch(new Request(`${ORIGIN}${CANCEL_PATH}`, { method: 'DELETE' }));
  await tick();

  assert.equal(p.posted.length, 1);
  assert.equal(p.posted[0].data.isImmediate, null);
});

// ---- 3b. Starlink's own Resume on a scheduled stop -------------------------------------

const RESUME_PATH = `/api/webagg/v1/public/subscriptions/line/${REF}/resume`;

await check('a PUT resume is posted as a resume, with the line read before it', async () => {
  const p = page({ [`GET ${SERVICE_LINE_PATH}`]: lineRead(true), [`PUT ${RESUME_PATH}`]: { status: 200, body: { errors: [], warnings: [], information: [], isValid: true } } });
  await p.window.fetch(SERVICE_LINE_PATH);
  await p.window.fetch(RESUME_PATH, { method: 'PUT', headers: { 'Content-Type': 'application/json', Authorization: `Bearer ${SECRET}` } });
  await tick();

  assert.deepEqual(p.posted[0].data, {
    source: 'slrc-observer', v: 1, kind: 'subscription_resume', reference: REF,
    before: { serviceLineId: SL }, httpStatus: 200, accepted: true, errorCodes: [],
  });
});

await check('a refused resume is reported refused', async () => {
  const p = page({ [`PUT ${RESUME_PATH}`]: { status: 400, body: { errors: [{ errorCode: 'NOTHING_TO_RESUME' }], isValid: false } } });
  XHR_SEND(p, 'PUT', RESUME_PATH, null);
  await tick();

  assert.equal(p.posted[0].data.kind, 'subscription_resume');
  assert.equal(p.posted[0].data.accepted, false);
  assert.deepEqual(p.posted[0].data.errorCodes, ['NOTHING_TO_RESUME']);
});

await check('a Standby line is remembered as Standby', async () => {
  const standby = lineRead(true, 'cy-standby-mode');
  standby.body.content.subscription.isStandby = true;
  const p = page({ [`GET ${SERVICE_LINE_PATH}`]: standby, [`POST ${UPDATE_PATH}`]: PROVEN });
  await p.window.fetch(SERVICE_LINE_PATH);
  await p.window.fetch(`${UPDATE_PATH}?schedule=false`, { method: 'POST', body: '{}' });
  await tick();

  assert.deepEqual(p.posted[0].data.before, { serviceLineId: SL, active: true, isStandby: true, productId: 'cy-standby-mode' });
});

// ---- 3c. 0.10.7: whether the target is Standby, from Starlink's change-options -------------

const OPTIONS_PATH = (sl) => `/api/webagg/v1/public/subscriptions/change-options/${sl}`;
const GR_UNLIMITED = 'gr-consumer-subscription-mini-mobile-regional-increased-0526';
const GR_100 = 'gr-consumer-subscription-roam-100-0526';
const updatePath = (product, ref = REF) => `/api/webagg/v1/public/subscriptions/line/${ref}/product/${product}/update`;
/** A change-options answer as Starlink sends it — prices, words and all. */
const optionsRead = (products, current = GR_UNLIMITED) => ({
  status: 200,
  body: { content: {
    currentProduct: { productId: current, isStandby: false, price: 95, description: SECRET, isoCurrencyCode: 'EUR' },
    pendingProduct: null,
    changeOptions: products.map(([productId, isStandby]) => ({
      productResponse: { productId, isStandby, price: 45, customerFacingPrice: 45, description: SECRET, name: SECRET, orderButton: SECRET },
      variants: [{ effectiveTimestamp: null, oneTimeAmount: 12.5, immediateCharges: [{ amount: 12.5, note: SECRET }] }],
    })),
    accountSecret: SECRET,
  } },
});
const grLine = (productId, isStandby = false) => {
  const read = lineRead(true, productId);
  read.body.content.subscription.isStandby = isStandby;
  return read;
};

await check('13/14. a move onto a Standby product carries Starlink\'s own flag — in either catalogue', async () => {
  for (const [current, standby] of [[UNLIMITED, 'cy-standby-mode'], [GR_UNLIMITED, 'gr-standby-mode']]) {
    const p = page({
      [`GET ${SERVICE_LINE_PATH}`]: grLine(current),
      [`GET ${OPTIONS_PATH(SL)}`]: optionsRead([[GR_100, false], [standby, true]], current),
      [`POST ${updatePath(standby)}`]: PROVEN,
    });
    await p.window.fetch(SERVICE_LINE_PATH);
    await p.window.fetch(OPTIONS_PATH(SL));
    await p.window.fetch(`${updatePath(standby)}?schedule=false`, { method: 'POST', body: '{}' });
    await tick();
    assert.equal(p.posted.length, 1, 'a read was posted');
    assert.equal(p.posted[0].data.targetIsStandby, true, standby);
    assert.equal(p.posted[0].data.productId, standby);
  }
});

await check('15. a move onto a product Starlink flags normal carries false', async () => {
  const p = page({
    [`GET ${SERVICE_LINE_PATH}`]: grLine(GR_UNLIMITED),
    [`GET ${OPTIONS_PATH(SL)}`]: optionsRead([[GR_100, false], ['gr-standby-mode', true]]),
    [`POST ${updatePath(GR_100)}`]: PROVEN,
  });
  await p.window.fetch(SERVICE_LINE_PATH);
  XHR_SEND(p, 'GET', OPTIONS_PATH(SL));
  await tick();
  XHR_SEND(p, 'POST', `${updatePath(GR_100)}?schedule=false`, '{}');
  await tick();
  assert.equal(p.posted[0].data.targetIsStandby, false, 'read by XHR, the same fact');
});

await check('19. one line\'s products never classify another line\'s update', async () => {
  const OTHER_SL = 'SL-DF-1111111-22';
  const OTHER_REF = 'bbbbbbbb-5c2e-4f7a-9d1b-2a6c0e9f4b11';
  const otherLine = lineRead(true, GR_UNLIMITED);
  otherLine.body.content.subscription.subscriptionReferenceId = OTHER_REF;
  const p = page({
    [`GET /api/webagg/v2/accounts/service-line/${OTHER_SL}`]: otherLine,
    [`GET ${OPTIONS_PATH(SL)}`]: optionsRead([[GR_100, false], ['gr-standby-mode', true]]),
    [`POST ${updatePath('gr-standby-mode', OTHER_REF)}`]: PROVEN,
    [`POST ${updatePath(GR_100, OTHER_REF)}`]: PROVEN,
  });
  // The options were read for SL; the update is on OTHER_SL's line.
  await p.window.fetch(`/api/webagg/v2/accounts/service-line/${OTHER_SL}`);
  await p.window.fetch(OPTIONS_PATH(SL));
  await p.window.fetch(`${updatePath('gr-standby-mode', OTHER_REF)}?schedule=false`, { method: 'POST', body: '{}' });
  await tick();
  assert.equal(p.posted[0].data.before.serviceLineId, OTHER_SL);
  assert.equal(p.posted[0].data.targetIsStandby, null, 'SL\'s products classified OTHER_SL\'s update');
  // No before-state at all: nothing to look the products up under.
  const q = page({ [`GET ${OPTIONS_PATH(SL)}`]: optionsRead([[GR_100, false]]), [`POST ${updatePath(GR_100)}`]: PROVEN });
  await q.window.fetch(OPTIONS_PATH(SL));
  await q.window.fetch(`${updatePath(GR_100)}?schedule=false`, { method: 'POST', body: '{}' });
  await tick();
  assert.equal(q.posted[0].data.targetIsStandby, null);
});

await check('20. the product memory is bounded, replaced by a fresh read, and kept across an accepted update', async () => {
  // At most 32 products per line: the 40th is not remembered.
  const many = Array.from({ length: 40 }, (_, i) => [`gr-p-${i}`, false]);
  const p = page({ [`GET ${SERVICE_LINE_PATH}`]: grLine(GR_UNLIMITED), [`GET ${OPTIONS_PATH(SL)}`]: optionsRead(many), [`POST ${updatePath('gr-p-39')}`]: PROVEN, [`POST ${updatePath('gr-p-10')}`]: PROVEN });
  await p.window.fetch(SERVICE_LINE_PATH);
  await p.window.fetch(OPTIONS_PATH(SL));
  await p.window.fetch(`${updatePath('gr-p-39')}?schedule=false`, { method: 'POST', body: '{}' });
  await tick();
  assert.equal(p.posted[0].data.targetIsStandby, null, 'more than the cap was remembered');

  // At most 20 lines: the oldest is dropped.
  const lines = Array.from({ length: 21 }, (_, i) => `SL-DF-90000${String(i).padStart(2, '0')}-11`);
  const routes = { [`GET ${SERVICE_LINE_PATH}`]: grLine(GR_UNLIMITED), [`POST ${updatePath(GR_100)}`]: PROVEN };
  routes[`GET ${OPTIONS_PATH(SL)}`] = optionsRead([[GR_100, false]]);
  for (const sl of lines) routes[`GET ${OPTIONS_PATH(sl)}`] = optionsRead([[GR_100, false]]);
  const q = page(routes);
  await q.window.fetch(SERVICE_LINE_PATH);
  await q.window.fetch(OPTIONS_PATH(SL));
  for (const sl of lines) await q.window.fetch(OPTIONS_PATH(sl));
  await q.window.fetch(`${updatePath(GR_100)}?schedule=false`, { method: 'POST', body: '{}' });
  await tick();
  assert.equal(q.posted[0].data.targetIsStandby, null, 'the memory grew past its bound');

  // An accepted update forgets the LINE (the next update needs a fresh line
  // read) and keeps the PRODUCTS: a product's Standby flag is the product's.
  const first = page({ [`GET ${SERVICE_LINE_PATH}`]: grLine(GR_UNLIMITED), [`GET ${OPTIONS_PATH(SL)}`]: optionsRead([[GR_100, false]]), [`POST ${updatePath(GR_100)}`]: PROVEN });
  await first.window.fetch(SERVICE_LINE_PATH);
  await first.window.fetch(OPTIONS_PATH(SL));
  await first.window.fetch(`${updatePath(GR_100)}?schedule=false`, { method: 'POST', body: '{}' });
  await first.window.fetch(`${updatePath(GR_100)}?schedule=false`, { method: 'POST', body: '{}' });
  await first.window.fetch(SERVICE_LINE_PATH);
  await first.window.fetch(`${updatePath(GR_100)}?schedule=false`, { method: 'POST', body: '{}' });
  await tick();
  assert.equal(first.posted[0].data.targetIsStandby, false);
  assert.equal(first.posted[1].data.before, null, 'an accepted update left its before-state to classify the next one');
  assert.equal(first.posted[2].data.targetIsStandby, false, 'an accepted update forgot what its products are');
  assert.notEqual(first.posted[2].data.before, null, 'the control: a fresh line read is a before-state again');
});

await check('20c. into Standby by hand, then out of it with no fresh options read: a reactivation, not an unknown update', async () => {
  const routes = {
    [`GET ${SERVICE_LINE_PATH}`]: grLine(GR_UNLIMITED),
    [`GET ${OPTIONS_PATH(SL)}`]: optionsRead([[GR_100, false], ['gr-standby-mode', true]]),
    [`POST ${updatePath('gr-standby-mode')}`]: PROVEN,
    [`POST ${updatePath(GR_UNLIMITED)}`]: PROVEN,
  };
  const p = page(routes);
  // The employee opens the plan page and moves the line into Standby.
  await p.window.fetch(SERVICE_LINE_PATH);
  await p.window.fetch(OPTIONS_PATH(SL));
  await p.window.fetch(`${updatePath('gr-standby-mode')}?schedule=false`, { method: 'POST', body: '{}' });
  // Starlink's page reads the line again — now in Standby — and NOT the options.
  routes[`GET ${SERVICE_LINE_PATH}`] = grLine('gr-standby-mode', true);
  await p.window.fetch(SERVICE_LINE_PATH);
  await p.window.fetch(`${updatePath(GR_UNLIMITED)}?schedule=false`, { method: 'POST', body: '{}' });
  await tick();

  assert.equal(p.posted.length, 2);
  const [into, out] = p.posted.map((m) => EVENTS.fromObserved(m.data));
  assert.equal(p.posted[0].data.targetIsStandby, true);
  assert.equal(into.operation, EVENTS.OPERATIONS.SUBSCRIPTION_UPDATE, 'a move into Standby was given a meaning');
  assert.equal(p.posted[1].data.targetIsStandby, false, 'the products were forgotten by the move into Standby');
  assert.deepEqual(p.posted[1].data.before, { serviceLineId: SL, active: true, isStandby: true, productId: 'gr-standby-mode' });
  assert.equal(out.operation, EVENTS.OPERATIONS.SERVICE_REACTIVATE);
  assert.equal(out.details.reactivation_path, 'standby');
  assert.equal(out.result, 'success');
});

await check('20b. a fresh change-options read replaces the line\'s products, never merges them', async () => {
  const refused = { status: 400, body: { errors: [{ errorCode: 'X' }], isValid: false } };
  const routes = {
    [`GET ${SERVICE_LINE_PATH}`]: grLine(GR_UNLIMITED),
    [`GET ${OPTIONS_PATH(SL)}`]: optionsRead([[GR_100, false]]),
    [`POST ${updatePath(GR_100)}`]: refused,
  };
  const p = page(routes);
  await p.window.fetch(SERVICE_LINE_PATH);
  await p.window.fetch(OPTIONS_PATH(SL));
  await p.window.fetch(`${updatePath(GR_100)}?schedule=false`, { method: 'POST', body: '{}' });
  // Starlink's next read no longer offers GR_100.
  routes[`GET ${OPTIONS_PATH(SL)}`] = optionsRead([['gr-standby-mode', true]]);
  await p.window.fetch(OPTIONS_PATH(SL));
  await p.window.fetch(`${updatePath(GR_100)}?schedule=false`, { method: 'POST', body: '{}' });
  await tick();
  assert.equal(p.posted[0].data.targetIsStandby, false, 'the control: the first read named it');
  assert.equal(p.posted[1].data.targetIsStandby, null, 'an older read\'s product survived a fresh one');
  // A refused update keeps the memory: the refusal changed nothing at Starlink.
  assert.equal(p.posted[1].data.before.serviceLineId, SL);
});

await check('a change-options look-alike off the allow-list never feeds the memory', async () => {
  for (const [method, url] of [
    ['GET', `${OPTIONS_PATH(SL)}/extra`],
    ['GET', `https://evil.example${OPTIONS_PATH(SL)}`],
    ['POST', OPTIONS_PATH(SL)],
  ]) {
    const p = page({
      [`GET ${SERVICE_LINE_PATH}`]: grLine(GR_UNLIMITED),
      [`${method} ${new URL(url, ORIGIN).pathname}`]: optionsRead([[GR_100, false]]),
      [`POST ${updatePath(GR_100)}`]: PROVEN,
    });
    await p.window.fetch(SERVICE_LINE_PATH);
    await p.window.fetch(url, { method });
    await p.window.fetch(`${updatePath(GR_100)}?schedule=false`, { method: 'POST', body: '{}' });
    await tick();
    assert.equal(p.posted[0].data.targetIsStandby, null, `${method} ${url} fed the observer`);
  }
  // A refused read (not 200) names nothing either.
  const q = page({ [`GET ${SERVICE_LINE_PATH}`]: grLine(GR_UNLIMITED), [`GET ${OPTIONS_PATH(SL)}`]: { ...optionsRead([[GR_100, false]]), status: 500 }, [`POST ${updatePath(GR_100)}`]: PROVEN });
  await q.window.fetch(SERVICE_LINE_PATH);
  await q.window.fetch(OPTIONS_PATH(SL));
  await q.window.fetch(`${updatePath(GR_100)}?schedule=false`, { method: 'POST', body: '{}' });
  await tick();
  assert.equal(q.posted[0].data.targetIsStandby, null);
});

await check('only Starlink\'s own boolean names a product Standby — anything else leaves it unknown', async () => {
  for (const flag of ['true', 1, null, {}]) {
    const p = page({
      [`GET ${SERVICE_LINE_PATH}`]: grLine(GR_UNLIMITED),
      [`GET ${OPTIONS_PATH(SL)}`]: optionsRead([['gr-standby-mode', flag]]),
      [`POST ${updatePath('gr-standby-mode')}`]: PROVEN,
    });
    await p.window.fetch(SERVICE_LINE_PATH);
    await p.window.fetch(OPTIONS_PATH(SL));
    await p.window.fetch(`${updatePath('gr-standby-mode')}?schedule=false`, { method: 'POST', body: '{}' });
    await tick();
    assert.equal(p.posted[0].data.targetIsStandby, null, `${JSON.stringify(flag)} was read as a flag`);
  }
});

await check('22. nothing of a change-options answer is posted but the one boolean for the updated product', async () => {
  const p = page({
    [`GET ${SERVICE_LINE_PATH}`]: grLine(GR_UNLIMITED),
    [`GET ${OPTIONS_PATH(SL)}`]: optionsRead([[GR_100, false], ['gr-standby-mode', true]]),
    [`POST ${updatePath(GR_100)}`]: PROVEN,
  });
  const headers = { Authorization: `Bearer ${SECRET}`, Cookie: `s=${SECRET}` };
  await p.window.fetch(SERVICE_LINE_PATH, { headers });
  await p.window.fetch(OPTIONS_PATH(SL), { headers });
  await tick();
  assert.equal(p.posted.length, 0, 'the change-options read was posted');
  await p.window.fetch(`${updatePath(GR_100)}?schedule=false`, { method: 'POST', headers, body: '{}' });
  await tick();
  assert.equal(p.posted.length, 1);
  const posted = JSON.stringify(p.posted);
  assert.ok(!posted.includes(SECRET), 'a change-options field reached a posted fact');
  for (const field of ['price', 'description', 'variants', 'gr-standby-mode', 'changeOptions', 'currency']) {
    assert.ok(!posted.includes(field), `posted: ${field}`);
  }
  assert.deepEqual(Object.keys(p.posted[0].data).sort(), ['accepted', 'before', 'errorCodes', 'httpStatus', 'kind', 'productId', 'reference', 'schedule', 'source', 'targetIsStandby', 'v']);
  // The read still reaches the page whole, and nothing extra was requested.
  assert.equal(p.sent.length, 3);
});

await check('a pause answer that is not a timestamp carries no effective date', async () => {
  const p = page({ [`DELETE ${CANCEL_PATH}`]: { status: 200, body: { content: { nested: SECRET }, isValid: true } } });
  await p.window.fetch(CANCEL_PATH, { method: 'DELETE', body: '{}' });
  await tick();

  assert.equal(p.posted[0].data.effectiveAt, null);
});

// ---- 3d. 0.21.0: a Priority line's data blocks, on Starlink's own editor ---------------
//
// The observed operation of 2026-11-10: Local Priority 50 GB -> 100 GB, «add to
// current cycle», PUT …/recurring-data answered 200 `isValid: true`.

const POOL_ID = 'DP-7f3a9c11-0b2e';
const B50 = 'cy-consumer-local-priority-50gb-data-block';
const B500 = 'cy-consumer-local-priority-500gb-data-block';
const RECURRING_PATH = `/api/webagg/v1/public/subscriptions/line/${REF}/recurring-data`;
const BULK_PATH = `/api/accounts/v1/accounts/public/data-pool/${POOL_ID}/bulk-reserved-data-blocks`;
const priorityRead = () => {
  const read = lineRead(true, 'cy-consumer-local-priority-0526');
  read.body.content.subscription.dataPoolId = POOL_ID;
  return read;
};
const upgradeBody = (extra = {}) => JSON.stringify({
  applyToCurrentMonth: true,
  recurringDataBlocks: [{ productId: B50, count: 2 }, { productId: B500, count: 0 }],
  secret: SECRET,
  ...extra,
});

await check('21. «add to current cycle» posts the path facts: the flag and the target, never the body', async () => {
  const p = page({ [`GET ${SERVICE_LINE_PATH}`]: priorityRead(), [`PUT ${RECURRING_PATH}`]: PROVEN });
  await p.window.fetch(SERVICE_LINE_PATH);
  const res = await p.window.fetch(RECURRING_PATH, { method: 'PUT', headers: { Authorization: `Bearer ${SECRET}` }, body: upgradeBody() });
  await tick();

  assert.equal(p.posted.length, 1);
  assert.deepEqual(p.posted[0].data, {
    source: 'slrc-observer',
    v: 1,
    kind: 'recurring_data',
    reference: REF,
    before: { serviceLineId: SL },
    applyToCurrentMonth: true,
    blocks: [{ productId: B50, count: 2 }, { productId: B500, count: 0 }],
    httpStatus: 200,
    accepted: true,
    errorCodes: [],
  });
  assert.ok(!JSON.stringify(p.posted).includes(SECRET), 'a secret reached a posted fact');
  // The page still reads its own answer.
  assert.equal((await res.json()).isValid, true);

  // ...and the content script records a data-block change, success, on that line.
  const event = EVENTS.fromObserved(p.posted[0].data);
  assert.deepEqual([event.operation, event.result, event.serviceLineId, event.succeeded], ['data_block_change', 'success', SL, true]);
  assert.deepEqual(event.details, {
    http_status: 200, change_path: 'recurring_data', apply_to_current_month: true,
    data_blocks: [{ product_id: B50, count: 2 }, { product_id: B500, count: 0 }],
  });
});

await check('22. the same by XHR, and a refusal is a refusal with codes only', async () => {
  const p = page({
    [`GET ${SERVICE_LINE_PATH}`]: priorityRead(),
    [`PUT ${RECURRING_PATH}`]: { status: 400, body: { isValid: false, errors: [{ errorCode: 'DataBlocks.Invalid', message: SECRET }] } },
  });
  XHR_SEND(p, 'GET', SERVICE_LINE_PATH);
  await tick();
  XHR_SEND(p, 'PUT', RECURRING_PATH, upgradeBody());
  await tick();

  assert.equal(p.posted.length, 1);
  assert.equal(p.posted[0].data.kind, 'recurring_data');
  assert.deepEqual([p.posted[0].data.accepted, p.posted[0].data.httpStatus, p.posted[0].data.errorCodes], [false, 400, ['DataBlocks.Invalid']]);
  assert.ok(!JSON.stringify(p.posted).includes(SECRET));
  assert.deepEqual(EVENTS.fromObserved(p.posted[0].data).result, 'failure');

  // A 200 that says it is NOT valid is a refusal too.
  const q = page({ [`PUT ${RECURRING_PATH}`]: { status: 200, body: { isValid: false, errors: [] } } });
  await q.window.fetch(RECURRING_PATH, { method: 'PUT', body: upgradeBody() });
  await tick();
  assert.equal(q.posted[0].data.accepted, false);
});

await check('23. a body that does not parse whole gives no target at all — never half of one', async () => {
  const bodies = [
    'not json',
    JSON.stringify({ applyToCurrentMonth: true, recurringDataBlocks: [{ productId: B50, count: 2 }, { productId: 'NOT A PRODUCT', count: 1 }] }),
    JSON.stringify({ applyToCurrentMonth: true, recurringDataBlocks: [{ productId: B50, count: 41 }] }),
    JSON.stringify({ applyToCurrentMonth: true, recurringDataBlocks: [] }),
    JSON.stringify({ applyToCurrentMonth: 'yes', recurringDataBlocks: [{ productId: B50, count: 2 }] }),
  ];
  for (const [i, body] of bodies.entries()) {
    const p = page({ [`PUT ${RECURRING_PATH}`]: PROVEN });
    await p.window.fetch(RECURRING_PATH, { method: 'PUT', body });
    await tick();
    const fact = p.posted[0].data;
    if (i === 4) {
      // A flag that is not a boolean is unknown; the blocks still read.
      assert.deepEqual([fact.applyToCurrentMonth, fact.blocks], [null, [{ productId: B50, count: 2 }]]);
    } else {
      assert.equal(fact.blocks, null, `body ${i} gave a target`);
    }
  }
});

await check('24. the monthly path: its pool named by the line read, its answer never trusted as proof', async () => {
  const p = page({ [`GET ${SERVICE_LINE_PATH}`]: priorityRead(), [`POST ${BULK_PATH}`]: { status: 200, body: { content: SECRET } } });
  await p.window.fetch(SERVICE_LINE_PATH);
  await p.window.fetch(BULK_PATH, {
    method: 'POST',
    body: JSON.stringify([
      { dataPoolId: POOL_ID, topUpProductId: B50, dataUnitType: 'Bytes', dataPerTopUp: 50000000000, reservedUnits: 2, applyToCurrentMonth: false },
      { dataPoolId: POOL_ID, topUpProductId: B500, dataUnitType: 'Bytes', dataPerTopUp: 500000000000, reservedUnits: 0, applyToCurrentMonth: false },
    ]),
  });
  await tick();

  assert.equal(p.posted.length, 1);
  assert.deepEqual(p.posted[0].data, {
    source: 'slrc-observer',
    v: 1,
    kind: 'bulk_reserved',
    dataPoolId: POOL_ID,
    serviceLineId: SL,
    applyToCurrentMonth: false,
    blocks: [{ productId: B50, count: 2 }, { productId: B500, count: 0 }],
    httpStatus: 200,
    accepted: true,
    errorCodes: [],
  });
  assert.ok(!JSON.stringify(p.posted).includes(SECRET));
  const event = EVENTS.fromObserved(p.posted[0].data);
  assert.deepEqual([event.operation, event.result, event.serviceLineId], ['data_block_change', 'verification_unknown', SL]);
});

await check('25. a monthly body for another pool, or mixed flags, names no target and no flag', async () => {
  const entry = (extra) => ({ dataPoolId: POOL_ID, topUpProductId: B50, reservedUnits: 2, applyToCurrentMonth: false, ...extra });
  const cases = [
    [[entry({ dataPoolId: 'DP-other-pool' })], { blocks: null, applyToCurrentMonth: null }],
    [[entry({}), entry({ topUpProductId: B500, reservedUnits: 0, applyToCurrentMonth: true })], { applyToCurrentMonth: null }],
  ];
  for (const [body, expected] of cases) {
    const p = page({ [`POST ${BULK_PATH}`]: PROVEN });
    await p.window.fetch(BULK_PATH, { method: 'POST', body: JSON.stringify(body) });
    await tick();
    for (const [key, value] of Object.entries(expected)) assert.deepEqual(p.posted[0].data[key], value, key);
  }
  // No line read named this pool: the line is unknown, never guessed.
  const p = page({ [`POST ${BULK_PATH}`]: PROVEN });
  await p.window.fetch(BULK_PATH, { method: 'POST', body: JSON.stringify([entry({})]) });
  await tick();
  assert.equal(p.posted[0].data.serviceLineId, null);
});

await check('26. only the two data-block routes, by their own methods and on Starlink\'s origin', async () => {
  const p = page();
  const other = [
    ['POST', RECURRING_PATH],
    ['GET', RECURRING_PATH],
    ['PUT', `${RECURRING_PATH}/extra`],
    ['PUT', `https://evil.example${RECURRING_PATH}`],
    ['PUT', BULK_PATH],
    ['POST', `https://evil.example${BULK_PATH}`],
    ['POST', `/api/accounts/v1/accounts/public/data-pool/${POOL_ID}/reserved-data-blocks/preview-current-month-blocks`],
    ['POST', `/api/webagg/v1/public/subscriptions/line/${REF}/top-up-data`],
  ];
  for (const [method, url] of other) {
    await p.window.fetch(url, { method, body: upgradeBody() });
    XHR_SEND(p, method, url, upgradeBody());
  }
  await tick();
  assert.equal(p.posted.length, 0, JSON.stringify(p.posted));
  assert.equal(p.sent.length, other.length * 2);
});

// ---- 4. the login accelerator still works ----------------------------------------------

await check('a 200 sign-in still redirects once and leaves the marker', async () => {
  const p = page({ 'POST /api/auth/v1/sign-in': { status: 200, body: {} } });
  await p.window.fetch('/api/auth/v1/sign-in', { method: 'POST', body: '{}' });
  await p.window.fetch('/api/auth/v1/sign-in', { method: 'POST', body: '{}' });
  await tick();

  assert.deepEqual(p.replaced, [`${ORIGIN}/account/home`]);
  assert.ok(p.storage.has('__slrcAccountHomeRedirectUntil'));
  assert.equal(p.posted.length, 0);
});

await check('a failed sign-in does not redirect', async () => {
  const p = page({ 'POST /api/auth/v1/sign-in': { status: 401, body: {} } });
  await p.window.fetch('/api/auth/v1/sign-in', { method: 'POST', body: '{}' });
  await tick();

  assert.deepEqual(p.replaced, []);
});

await check('loading twice wraps once', async () => {
  const p = page({ [`DELETE ${CANCEL_PATH}`]: { status: 200, body: { isValid: true } } });
  vm.runInContext(source, p.window);
  await p.window.fetch(CANCEL_PATH, { method: 'DELETE', body: '{}' });
  await tick();

  assert.equal(p.posted.length, 1);
});

// Starlink useCustomClient (observed 2026-11-12, account 1030) calls
// fetch(Request), not fetch(url, { body }). Its actual body has the zero row.
await check('Request input: real current-cycle body survives to recorded event and sync effect', async () => {
  const p = page({ [`GET ${SERVICE_LINE_PATH}`]: priorityRead(), [`PUT ${RECURRING_PATH}`]: PROVEN });
  await p.window.fetch(SERVICE_LINE_PATH);
  const request = new Request(ORIGIN + RECURRING_PATH, { method: 'PUT', body: upgradeBody() });
  const promise = p.window.fetch(request);
  assert.equal(promise, p.nativePromise(), 'observer replaced the native promise');
  const response = await promise;
  await tick();
  assert.deepEqual(p.posted[0].data.blocks, [{ productId: B50, count: 2 }, { productId: B500, count: 0 }]);
  assert.equal(p.posted[0].data.applyToCurrentMonth, true);
  const event = EVENTS.fromObserved(p.posted[0].data);
  assert.equal(event.details.apply_to_current_month, true);
  const effect = POST_SYNC.effectFor(event, '2026-11-12T05:07:30Z');
  assert.equal(effect.kind, 'data_blocks');
  assert.equal(effect.proof.currentCycle, true);
  assert.deepEqual(effect.proof.blocks, [{ productId: B50, count: 2 }, { productId: B500, count: 0 }]);
  assert.deepEqual(event.details.data_blocks, [{ product_id: B50, count: 2 }, { product_id: B500, count: 0 }]);
  assert.equal(await request.text(), upgradeBody(), 'observer consumed the original request');
  assert.equal((await response.json()).isValid, true, 'observer consumed the original response');
  assert.equal(p.sent.filter((x) => x.method === 'PUT').length, 1, 'write was repeated');
  assert.ok(!JSON.stringify(p.posted).includes(SECRET));
});

await check('Request input: explicit body overrides the Request body; unknown override never falls back', async () => {
  for (const override of [upgradeBody({ applyToCurrentMonth: false }), new URLSearchParams('unreadable=1')]) {
    const p = page({ [`PUT ${RECURRING_PATH}`]: PROVEN });
    await p.window.fetch(new Request(ORIGIN + RECURRING_PATH, { method: 'PUT', body: upgradeBody() }), { body: override });
    await tick();
    assert.equal(p.posted[0].data.applyToCurrentMonth, typeof override === 'string' ? false : null);
    assert.equal(p.posted[0].data.blocks === null, typeof override !== 'string');
  }
});

await check('Request input: off-allow-list bodies are never cloned; unreadable bodies stay unknown', async () => {
  const p = page({ [`PUT ${RECURRING_PATH}`]: PROVEN });
  const excluded = new Request(ORIGIN + '/api/private/unrelated', { method: 'POST', body: SECRET });
  let inspected = 0;
  excluded.clone = () => { inspected++; throw new Error('excluded request body inspected'); };
  await p.window.fetch(excluded);
  // A recognized bodyless route is important too: deleting only READS_BODY
  // must not be hidden by the route allow-list rejecting the request first.
  const read = new Request(ORIGIN + SERVICE_LINE_PATH);
  read.clone = () => { inspected++; throw new Error('bodyless request inspected'); };
  await p.window.fetch(read);
  assert.equal(inspected, 0, 'a body outside the narrow body allow-list was inspected');
  assert.equal(p.posted.length, 0);
  const broken = new Request(ORIGIN + RECURRING_PATH, { method: 'PUT', body: upgradeBody() });
  broken.clone = () => { throw new Error('unreadable clone'); };
  await p.window.fetch(broken);
  await tick();
  assert.equal(p.posted[0].data.blocks, null);
  assert.equal(p.sent.length, 3);
});

await check('Request input: oversized and stalled bodies fail closed without delaying the native request', async () => {
  for (const oversized of [true, false]) {
    const p = page({ [`PUT ${RECURRING_PATH}`]: PROVEN });
    const request = new Request(ORIGIN + RECURRING_PATH, {
      method: 'PUT', body: oversized ? upgradeBody({ padding: 'x'.repeat(17000) }) : upgradeBody(),
    });
    if (!oversized) {
      // The clone is unreadable indefinitely; the actual send must not wait.
      request.clone = () => ({ body: new ReadableStream({ start() {} }) });
    }
    const response = await p.window.fetch(request);
    assert.equal((await response.json()).isValid, true);
    assert.equal(p.sent.length, 1);
    await new Promise((r) => setTimeout(r, oversized ? 20 : 1100));
    assert.equal(p.posted.length, 1);
    assert.equal(p.posted[0].data.blocks, null);
    assert.equal(p.posted[0].data.applyToCurrentMonth, null);
  }
});

await check('Request input: null/undefined init body inherits the Request body', async () => {
  for (const body of [null, undefined]) {
    const p = page({ [`PUT ${RECURRING_PATH}`]: PROVEN });
    await p.window.fetch(new Request(ORIGIN + RECURRING_PATH, { method: 'PUT', body: upgradeBody() }), { body });
    await tick();
    assert.equal(p.posted[0].data.applyToCurrentMonth, true);
    assert.equal(p.posted[0].data.blocks[0].count, 2);
  }
});

await check('string override byte limit counts UTF-8 bytes, not UTF-16 characters', async () => {
  const p = page({ [`PUT ${RECURRING_PATH}`]: PROVEN });
  const body = upgradeBody({ padding: 'ع'.repeat(9000) });
  assert.ok(body.length < 16384 && new TextEncoder().encode(body).byteLength > 16384);
  await p.window.fetch(RECURRING_PATH, { method: 'PUT', body });
  await tick();
  assert.equal(p.posted[0].data.blocks, null);
  const control = page({ [`PUT ${RECURRING_PATH}`]: PROVEN });
  await control.window.fetch(RECURRING_PATH, { method: 'PUT', body: upgradeBody({ padding: 'ع'.repeat(100) }) });
  await tick();
  assert.equal(control.posted[0].data.blocks[0].count, 2);
});

if (failures.length > 0) {
  console.error(`\n${failures.length} page-observer case(s) failed`);
  process.exit(1);
}

console.log(`\n${passed} cases passed`);
