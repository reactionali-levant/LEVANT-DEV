/*
 * The operation-event outbox, executed through the REAL worker.
 *
 * background.js is loaded with a stubbed `chrome` (an in-memory
 * chrome.storage.local that survives a "restart") and a fake LEVANT that
 * applies the server's own replay rule: a new id is a row (201), the same id
 * with the same facts is a replay (200, no row), the same id with different
 * facts is `operation_event_reused` (409). So "one row" below means what it
 * means in production.
 *
 * A restart is a second import of background.js over the same storage: a
 * fresh worker with nothing in memory.
 *
 * Called by `UnifiedExtensionPackageTest`, which fails if this exits non-zero.
 *
 * argv: <path to the extension directory>
 */

import { strict as assert } from 'node:assert';
import { pathToFileURL } from 'node:url';
import path from 'node:path';

const dir = process.argv[2];
const backgroundUrl = pathToFileURL(path.join(dir, 'background.js')).href;
const { OUTBOX_KEY, OUTBOX_MAX_ENTRIES, OUTBOX_MAX_AGE_MS, keepable, createEventOutbox } = await import(pathToFileURL(path.join(dir, 'event-outbox.js')).href);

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

// ---- the clock, the storage, the fake LEVANT ---------------------------------------------

let clock = Date.parse('2026-09-27T12:00:00Z');
Date.now = () => clock;
const advance = (ms) => { clock += ms; };

const TOKEN = 'levent-bearer-token-value-0123456789abcdef';

let store;
function freshStore() {
  store = { apiBaseUrl: 'https://levent.test', apiToken: TOKEN, opsPairingEpoch: 'pairing-1' };
}

const storageArea = {
  get: async (keys) => {
    const list = keys === null || keys === undefined ? Object.keys(store) : Array.isArray(keys) ? keys : [keys];
    const out = {};
    for (const key of list) if (key in store) out[key] = structuredClone(store[key]);
    return out;
  },
  set: async (items) => { for (const [k, v] of Object.entries(items)) store[k] = structuredClone(v); },
  remove: async (keys) => { for (const k of Array.isArray(keys) ? keys : [keys]) delete store[k]; },
};

let listener = null;
globalThis.chrome = {
  runtime: {
    id: 'test',
    onConnect: { addListener: () => {} }, onMessage: { addListener: (fn) => { listener = fn; } },
    getManifest: () => ({ version: '0.8.0' }),
  },
  // The worker purges its automatic-sync queue on a pairing change; nothing here depends on it.
  storage: { local: storageArea, session: storageArea, onChanged: { addListener: () => {} } },
  permissions: { contains: async () => true },
  tabs: { create: async () => ({}) },
};

const canonical = (v) => (Array.isArray(v) ? v.map(canonical)
  : v && typeof v === 'object' ? Object.fromEntries(Object.keys(v).sort().map((k) => [k, canonical(v[k])])) : v);

/** The server's rule, reduced to what matters here. */
class FakeLevent {
  constructor() {
    this.rows = new Map();
    this.requests = [];
    this.syncs = [];
    this.mode = 'up'; // up | down (network) | error500 | lose (record, then drop the answer) | unauth
    this.failIds = new Set();
  }

  async fetch(url, init) {
    const target = new URL(url);
    // Every request, whatever its route: which token it carried.
    this.sent = this.sent || [];
    this.sent.push({ route: target.pathname, authorization: init && init.headers ? init.headers.Authorization : null,
      eventId: target.pathname === '/api/starlink/operations/events' ? JSON.parse(init.body).event_id : null });
    if (target.pathname === '/api/starlink/operations/capabilities') {
      this.capabilities = (this.capabilities || 0) + 1;
      return respond(200, { operations: true, operations_eligible: true, provider_sync: { mode: 'live', snapshot_version: 1 } });
    }
    if (target.pathname === '/api/starlink/operations/provider-sync') {
      this.syncs.push(JSON.parse(init.body));
      return respond(200, { outcome: 'exact_match', success: true });
    }
    if (target.pathname !== '/api/starlink/operations/events') return respond(404, { code: 'not_found' });

    const body = JSON.parse(init.body);
    this.requests.push({ body, authorization: init.headers.Authorization });
    if (this.mode === 'down') throw new TypeError('Failed to fetch');
    if (this.mode === 'unauth') return respond(401, { code: 'unauthenticated' });
    if (this.mode === 'error500' || this.failIds.has(body.event_id)) return respond(500, { code: 'internal_error' });

    // The server's fingerprint: every fact but the id and this attempt's clock reading.
    const digest = JSON.stringify(canonical({ ...body, event_id: undefined, client_sent_at: undefined }));
    const existing = this.rows.get(body.event_id);
    let answer;
    if (!existing) {
      this.rows.set(body.event_id, { digest, order: this.rows.size });
      answer = respond(201, { event_id: body.event_id, recorded: true });
    } else if (existing.digest === digest) {
      answer = respond(200, { event_id: body.event_id, recorded: false });
    } else {
      answer = respond(409, { code: 'operation_event_reused' });
    }
    if (this.mode === 'lose') throw new TypeError('the answer was lost');
    return answer;
  }
}

function respond(status, json) {
  return { ok: status >= 200 && status < 300, status, json: async () => json };
}

let levent;
globalThis.fetch = (url, init) => levent.fetch(url, init);

let instance = 0;
async function startWorker() {
  instance++;
  await import(`${backgroundUrl}?worker=${instance}`);
  const worker = listener;
  await settle();
  return (message) => new Promise((resolve) => {
    const keep = worker(message, { tab: { url: 'https://starlink.com/account/home' } }, resolve);
    if (keep !== true) resolve(undefined);
  });
}

const settle = () => new Promise((r) => setTimeout(r, 20));
const outbox = () => store[OUTBOX_KEY] || [];

let seq = 0;
const newId = () => `c0ffee00-0000-4000-8000-${String(++seq).padStart(12, '0')}`;
const event = (overrides = {}) => ({
  eventId: newId(),
  occurredAt: new Date(clock).toISOString(),
  correlationId: newId(),
  operation: 'service_pause',
  source: 'extension_action',
  result: 'success',
  aliasEvidence: [{ source: 'signed_in_user', email: 'ahmadsyria271@shamstar.site' }],
  device: { dishSerialNumber: '4PBA068083778CT', kitNumber: 'KIT406770602WWC', userTerminalId: '2130880c-80616403-d992e656', accountReferenceId: 'ACC-DF-1111000-46' },
  serviceLineId: 'SL-DF-9862000-72',
  accountReference: 'ACC-DF-1111000-46',
  productId: null,
  previousValue: 'فعال',
  newValue: 'إيقاف مؤقت',
  errorCode: null,
  details: { http_status: 200, is_immediate: false, effective_at: '2026-10-26T00:00:00Z' },
  ...overrides,
});

async function scenario(fn) {
  freshStore();
  levent = new FakeLevent();
  const send = await startWorker();
  await fn(send);
}

const report = (send, e) => send({ type: 'opsReportEvent', event: e });

// ---- 1. delivery ---------------------------------------------------------------------------

await check('a first delivery that succeeds leaves nothing behind', () => scenario(async (send) => {
  const res = await report(send, event());
  assert.deepEqual(res, { ok: true, recorded: true, queued: false });
  assert.equal(levent.rows.size, 1);
  assert.deepEqual(outbox(), []);
}));

await check('the body is stored BEFORE the first attempt', () => scenario(async (send) => {
  let storedAtAttempt = null;
  const original = levent.fetch.bind(levent);
  levent.fetch = async (url, init) => { storedAtAttempt = outbox().map((e) => e.body.event_id); return original(url, init); };
  const e = event();
  await report(send, e);
  assert.deepEqual(storedAtAttempt, [e.eventId]);
}));

await check('an answer lost after LEVANT recorded it: the SAME id and body again, a replay, one row', () => scenario(async (send) => {
  const e = event();
  levent.mode = 'lose';
  const first = await report(send, e);
  assert.deepEqual(first, { ok: true, recorded: false, queued: true });
  assert.equal(levent.rows.size, 1, 'LEVANT did record it');
  assert.equal(outbox().length, 1, 'but the worker cannot know, so it keeps it');

  levent.mode = 'up';
  await report(send, event()); // the next event is a moment to retry
  const attempts = levent.requests.filter((r) => r.body.event_id === e.eventId);
  assert.equal(attempts.length, 2);
  // Everything but this attempt's own clock reading is the stored body.
  const facts = ({ client_sent_at: _sentAt, ...rest }) => rest;
  assert.deepEqual(facts(attempts[1].body), facts(attempts[0].body), 'the retry changed the body');
  assert.equal(levent.rows.size, 2, 'the retry made a second row for the same event');
  assert.deepEqual(outbox(), []);
}));

await check('a temporary 500 keeps the event; a later moment delivers it', () => scenario(async (send) => {
  levent.mode = 'error500';
  const e = event();
  assert.deepEqual(await report(send, e), { ok: true, recorded: false, queued: true });
  assert.equal(outbox().length, 1);
  levent.mode = 'up';
  await report(send, event());
  assert.ok(levent.rows.has(e.eventId));
  assert.deepEqual(outbox(), []);
}));

await check('a network failure keeps the event', () => scenario(async (send) => {
  levent.mode = 'down';
  await report(send, event());
  assert.equal(outbox().length, 1);
  assert.equal(levent.rows.size, 0);
}));

await check('a worker restart: the event survives and the new worker delivers it, same id', () => scenario(async (send) => {
  levent.mode = 'down';
  const e = event();
  await report(send, e);
  levent.mode = 'up';
  advance(60 * 1000);
  await startWorker(); // nothing in memory — only storage
  await settle();
  assert.ok(levent.rows.has(e.eventId), 'the restarted worker did not deliver it');
  assert.deepEqual(outbox(), []);
}));

await check('two different events waiting: each delivered once, in order', () => scenario(async (send) => {
  levent.mode = 'down';
  const a = event();
  const b = event();
  await report(send, a);
  await report(send, b);
  assert.equal(outbox().length, 2);
  levent.mode = 'up';
  await report(send, event());
  assert.deepEqual([...levent.rows.keys()].slice(0, 2), [a.eventId, b.eventId]);
  assert.equal(levent.rows.size, 3, 'one row per event, and no more');
  assert.deepEqual(outbox(), []);
}));

await check('an older event on the same line still failing holds back the newer one', () => scenario(async (send) => {
  const a = event();
  levent.failIds.add(a.eventId);
  await report(send, a);
  const b = event();
  assert.deepEqual(await report(send, b), { ok: true, recorded: false, queued: true });
  assert.ok(!levent.rows.has(b.eventId), 'the newer event overtook the older one on its line');
  // A different line is not held back.
  const c = event({ serviceLineId: 'SL-DF-1234567-89' });
  assert.deepEqual(await report(send, c), { ok: true, recorded: true, queued: false });
  levent.failIds.clear();
  await report(send, event());
  const order = [...levent.rows.keys()];
  assert.ok(order.indexOf(a.eventId) < order.indexOf(b.eventId));
}));

await check('a retry carries the byte-identical operation time, and only its own delivery clock differs', () => scenario(async (send) => {
  const e = event({ occurredAt: '2026-09-27T20:00:00.000Z' });
  levent.mode = 'down';
  await report(send, e);
  advance(2 * 60 * 60 * 1000); // two hours later
  levent.mode = 'up';
  await report(send, event());

  const attempts = levent.requests.filter((r) => r.body.event_id === e.eventId);
  assert.equal(attempts.length, 2);
  assert.equal(attempts[0].body.client_occurred_at, '2026-09-27T20:00:00.000Z');
  assert.equal(attempts[1].body.client_occurred_at, attempts[0].body.client_occurred_at);
  assert.notEqual(attempts[1].body.client_sent_at, attempts[0].body.client_sent_at, 'each attempt reads its own clock');
  assert.equal(attempts[1].body.client_sent_at, new Date(clock).toISOString());
  const { client_sent_at: a, ...first } = attempts[0].body;
  const { client_sent_at: b, ...second } = attempts[1].body;
  assert.deepEqual(second, first, 'the retry is not the same event');
  assert.ok(levent.rows.has(e.eventId));
}));

await check('the delivery clock is never stored with the event', () => scenario(async (send) => {
  levent.mode = 'down';
  await report(send, event());
  const kept = outbox()[0].body;
  assert.equal('client_sent_at' in kept, false);
  assert.equal(typeof kept.client_occurred_at, 'string');
}));

await check('an operation time that is not a strict instant is sent as none, never guessed', () => scenario(async (send) => {
  await report(send, event({ occurredAt: '2026-09-27 20:00' }));
  assert.equal(levent.requests[0].body.client_occurred_at, null);
  assert.equal(levent.rows.size, 1, 'the operation is still recorded');
}));

// ---- 2. what is never retried --------------------------------------------------------------

await check('a 409 reuse (changed facts under one id) is dropped, not retried forever', () => scenario(async (send) => {
  const e = event();
  await report(send, e);
  const changed = await report(send, { ...e, newValue: 'something else' });
  assert.equal(changed.ok, false);
  assert.equal(changed.error, 'operation_event_reused');
  assert.deepEqual(outbox(), []);
  const before = levent.requests.length;
  advance(60 * 60 * 1000);
  await report(send, event());
  assert.equal(levent.requests.length, before + 1, 'the refused body was tried again');
}));

await check('a 401 holds the event for the pairing; ending that pairing drops it unsent', () => scenario(async (send) => {
  levent.mode = 'unauth';
  const e = event();
  assert.deepEqual(await report(send, e), { ok: true, recorded: false, queued: true });
  assert.equal(outbox().length, 1);
  // Somebody pairs this browser anew: a new marker is written with the token.
  store.opsPairingEpoch = 'pairing-2';
  levent.mode = 'up';
  const before = levent.requests.length;
  await report(send, event());
  assert.ok(!levent.requests.slice(before).some((r) => r.body.event_id === e.eventId), 'sent under another pairing');
  assert.ok(!levent.rows.has(e.eventId));
}));

await check('an expired token ends the pairing: its waiting events are never sent under the next one', () => scenario(async (send) => {
  levent.mode = 'down';
  const e = event();
  await report(send, e);
  const expired = levent.fetch.bind(levent);
  levent.fetch = async () => respond(401, { code: 'token_expired' });
  await report(send, event());
  assert.equal(store.apiToken, undefined, 'the expired token was kept');
  assert.notEqual(store.opsPairingEpoch, 'pairing-1', 'the pairing did not end with its token');
  levent.fetch = expired;
  levent.mode = 'up';
  store.apiToken = 'the-next-person-0123456789abcdef';
  await report(send, event());
  assert.ok(!levent.rows.has(e.eventId));
}));

// ---- 3. bounds -------------------------------------------------------------------------------

await check(`at most ${OUTBOX_MAX_ENTRIES} events are kept; the oldest go first`, () => scenario(async (send) => {
  levent.mode = 'down';
  const ids = [];
  for (let i = 0; i < OUTBOX_MAX_ENTRIES + 5; i++) {
    const e = event();
    ids.push(e.eventId);
    await report(send, e);
  }
  const kept = outbox().map((x) => x.body.event_id);
  assert.equal(kept.length, OUTBOX_MAX_ENTRIES);
  assert.deepEqual(kept, ids.slice(5));
}));

await check('an event older than the expiry is dropped undelivered', () => scenario(async (send) => {
  levent.mode = 'down';
  const e = event();
  await report(send, e);
  advance(OUTBOX_MAX_AGE_MS + 1000);
  levent.mode = 'up';
  await report(send, event());
  assert.ok(!levent.rows.has(e.eventId));
  assert.deepEqual(outbox(), []);
}));

await check('the backoff grows with each failure', () => scenario(async (send) => {
  levent.mode = 'error500';
  const e = event({ serviceLineId: 'SL-DF-5555555-55' });
  await report(send, e);
  // Three more eager moments: four failed attempts, a four-minute backoff.
  for (let i = 0; i < 3; i++) await report(send, event({ serviceLineId: 'SL-DF-6666666-66', eventId: newId() }));
  assert.equal(levent.requests.filter((r) => r.body.event_id === e.eventId).length, 4);
  levent.mode = 'up';
  advance(2 * 60 * 1000); // past a one-failure backoff, inside a four-failure one
  await send({ type: 'opsCapabilities' });
  await settle();
  assert.ok(!levent.rows.has(e.eventId), 'an idle moment ignored the backoff');
  advance(4 * 60 * 1000);
  await send({ type: 'opsCapabilities' });
  await settle();
  assert.ok(levent.rows.has(e.eventId));
}));

await check('the same event handed over twice keeps its FIRST facts', () => scenario(async (send) => {
  levent.mode = 'down';
  const e = event();
  await report(send, e);
  await report(send, { ...e, newValue: 'a later, different value' });
  assert.equal(outbox().length, 1);
  levent.mode = 'up';
  await report(send, event());
  const delivered = levent.requests.filter((r) => r.body.event_id === e.eventId).pop();
  assert.equal(delivered.body.new_value, 'إيقاف مؤقت');
}));

await check('the outbox fences its own storage, whatever body a caller hands it', async () => {
  const memory = {};
  const box = createEventOutbox({
    storage: { get: async (k) => ({ [k]: memory[k] }), set: async (items) => Object.assign(memory, structuredClone(items)) },
    deliver: async () => ({ kind: 'retry', code: 'network' }),
    now: () => clock,
    pairing: async () => 'p',
  });
  await box.submit({
    event_id: newId(), operation: 'service_pause', cookie: 'session=abc', authorization: 'Bearer abc',
    // A delivery attempt's clock reading belongs to the attempt, never to the stored event.
    client_occurred_at: '2026-09-27T20:00:00.000Z', client_sent_at: '2026-09-27T22:00:00.000Z',
    details: { http_status: 200, response: { body: 'raw' } }, device: { kit_number: 'KIT1', token: TOKEN },
  });
  const kept = JSON.stringify(memory[OUTBOX_KEY]);
  for (const forbidden of ['cookie', 'Bearer', 'authorization', TOKEN, 'raw', 'response', 'client_sent_at']) {
    assert.ok(!kept.includes(forbidden), `the outbox kept ${forbidden}`);
  }
  assert.ok(kept.includes('KIT1'), 'the control: the allowed facts were kept');
  assert.ok(kept.includes('2026-09-27T20:00:00.000Z'), 'the control: the operation time was kept');
});

await check('an idle moment retries only after the backoff — and then does deliver', () => scenario(async (send) => {
  levent.mode = 'down';
  const e = event();
  await report(send, e);
  const attempts = levent.requests.length;
  levent.mode = 'up';
  await send({ type: 'opsCapabilities' }); // idle, inside the backoff
  await settle();
  assert.equal(levent.capabilities, 1, 'the capabilities call itself did not happen');
  assert.equal(levent.requests.length, attempts, 'an idle moment hammered LEVANT');

  advance(2 * 60 * 1000); // past the backoff
  await send({ type: 'opsCapabilities' });
  await settle();
  assert.ok(levent.rows.has(e.eventId), 'an idle moment past the backoff did not deliver');
  assert.deepEqual(outbox(), []);
}));

// ---- 4. nothing secret, nothing raw -----------------------------------------------------------

await check('no cookie, token, header, password, code or raw provider data reaches the stored event', () => scenario(async (send) => {
  levent.mode = 'down';
  const hostile = event({
    cookie: 'session=abc', authorization: 'Bearer abc', token: TOKEN, password: 'hunter2', verificationCode: '123456',
    rawResponse: { isValid: true, secret: 's' }, requestBody: '{"x":1}', headers: { Authorization: 'Bearer abc' },
    details: { http_status: 200, is_immediate: false, raw: { body: 'x' }, cookie: 'c', provider_error_codes: ['OK', { raw: 1 }] },
    device: { dishSerialNumber: '4PBA068083778CT', authorization: 'Bearer abc', cookie: 'c' },
    aliasEvidence: [{ source: 'signed_in_user', email: 'ahmadsyria271@shamstar.site', password: 'p' }],
  });
  await report(send, hostile);
  const kept = JSON.stringify(outbox());
  for (const forbidden of ['cookie', 'authorization', 'Authorization', 'Bearer', TOKEN, 'hunter2', 'password', '123456', 'rawResponse', 'requestBody', 'headers', 'secret', '"raw"']) {
    assert.ok(!kept.includes(forbidden), `the outbox kept ${forbidden}`);
  }
  // The control: the facts the contract allows are all there.
  const body = outbox()[0].body;
  assert.equal(body.event_id, hostile.eventId);
  assert.equal(body.device.dish_serial_number, '4PBA068083778CT');
  assert.deepEqual(body.details, { http_status: 200, is_immediate: false, provider_error_codes: ['OK'] });
}));

await check('keepable() rebuilds a body from the contract\'s keys alone, whoever calls it', () => {
  const kept = keepable({
    event_id: 'c0ffee00-0000-4000-8000-000000000999', operation: 'service_pause', cookie: 'c', raw: { a: 1 },
    alias_evidence: [{ source: 's', email: 'e', token: 't' }], device: { kit_number: 'K', cookie: 'c' },
    details: { http_status: 200, body: '{}' }, previous_value: { nested: true },
  });
  assert.deepEqual(kept, {
    event_id: 'c0ffee00-0000-4000-8000-000000000999', operation: 'service_pause',
    alias_evidence: [{ source: 's', email: 'e' }], device: { kit_number: 'K' }, details: { http_status: 200 },
  });
  assert.equal(keepable({ event_id: 'not-a-uuid' }), null);
});

await check('0.21.0: a data-block change keeps its path, flag and target — each block as a product id and a count only', () => {
  const kept = keepable({
    event_id: 'c0ffee00-0000-4000-8000-000000000998', operation: 'data_block_change',
    details: {
      http_status: 200, change_path: 'recurring_data', apply_to_current_month: true, body: '{"x":1}',
      data_blocks: [{ product_id: 'cy-a-b', count: 2, raw: { secret: 1 } }, { product_id: 'cy-a-c', count: 0, token: 't' }],
    },
  });
  assert.deepEqual(kept.details, {
    http_status: 200, change_path: 'recurring_data', apply_to_current_month: true,
    data_blocks: [{ product_id: 'cy-a-b', count: 2 }, { product_id: 'cy-a-c', count: 0 }],
  });
});

// ---- 5. the sync waits for its own operation -------------------------------------------------

await check('a sync whose operation is still waiting is not sent; another sync is', () => scenario(async (send) => {
  levent.mode = 'down';
  const e = event();
  await report(send, e);
  levent.mode = 'error500';
  const snapshot = (correlation) => ({
    snapshot_version: 1, client_operation_id: newId(), correlation_id: correlation, extension_version: '0.8.0',
    observed_at: '2026-09-27T12:00:00Z', account: {}, alias_evidence: [], service_line: null, billing: null,
    billing_contacts: null, read_errors: [],
  });
  const blocked = await send({ type: 'opsProviderSync', snapshot: snapshot(e.correlationId) });
  assert.equal(blocked.ok, false);
  assert.equal(blocked.error, 'operation_event_pending');
  assert.equal(levent.syncs.length, 0, 'the sync went ahead of its operation');

  const other = await send({ type: 'opsProviderSync', snapshot: snapshot(newId()) });
  assert.equal(other.ok, true);
  assert.equal(levent.syncs.length, 1);
}));

await check('a sync first delivers the operation it follows, then runs', () => scenario(async (send) => {
  levent.mode = 'down';
  const e = event();
  await report(send, e);
  levent.mode = 'up';
  const res = await send({ type: 'opsProviderSync', snapshot: {
    snapshot_version: 1, client_operation_id: newId(), correlation_id: e.correlationId, extension_version: '0.8.0',
    observed_at: '2026-09-27T12:00:00Z', account: {}, alias_evidence: [], service_line: null, billing: null,
    billing_contacts: null, read_errors: [],
  } });
  assert.equal(res.ok, true);
  assert.ok(levent.rows.has(e.eventId));
  assert.equal(levent.syncs.length, 1);
}));

// ---- 6. a re-pair DURING delivery: an event goes out as its own person or not at all ------

const TOKEN_B = 'levent-bearer-token-employee-b-9876543210';
const asA = `Bearer ${TOKEN}`;
const asB = `Bearer ${TOKEN_B}`;
const sentWith = (auth) => (levent.sent || []).filter((r) => r.authorization === auth);
const rePairToB = () => { store.apiToken = TOKEN_B; store.opsPairingEpoch = 'pairing-B'; };
/** LEVANT is back: from here on, what is sent is what the case is about. */
const goUp = () => { levent.mode = 'up'; levent.sent = []; };
/** A new event: the moment the outbox flushes everything waiting, eagerly (as in production). */
const trigger = (send) => report(send, event());

/** Run `act` the first time the worker reads exactly `keys` from storage — then answer that read. */
function onRead(keys, act) {
  const realGet = storageArea.get;
  storageArea.get = async (asked) => {
    const list = Array.isArray(asked) ? asked : [asked];
    if (list.length === keys.length && keys.every((k) => list.includes(k))) {
      storageArea.get = realGet;
      await act();
    }
    return realGet(asked);
  };
  return () => { storageArea.get = realGet; };
}
const DELIVERY_READ = ['apiBaseUrl', 'apiToken', 'opsPairingEpoch'];

/** Hold the next request to `route` until released; `during` runs while it is out. */
function holdRequest(route, during) {
  const real = levent.fetch.bind(levent);
  let release;
  const gate = new Promise((r) => { release = r; });
  levent.fetch = async (url, init) => {
    if (new URL(url).pathname !== route) return real(url, init);
    levent.fetch = real;
    const answer = real(url, init);
    await during();
    await gate;
    return answer;
  };
  return (override) => release(override);
}

await check('A: re-paired BEFORE the delivery read — nothing is sent, the event is dropped, B never gets it', () => scenario(async (send) => {
  levent.mode = 'down';
  const e = event();
  await report(send, e);
  goUp();
  const restore = onRead(DELIVERY_READ, rePairToB);
  try {
    await trigger(send);
    await settle();
  } finally {
    restore();
  }
  assert.deepEqual(levent.sent, [], 'an event of the last pairing went out');
  assert.ok(!levent.rows.has(e.eventId));
  assert.deepEqual(outbox(), [], 'the event outlived its pairing');
  await report(send, event()); // B's own event, and a moment to retry
  assert.ok(!levent.rows.has(e.eventId), 'B inherited the event');
}));

await check('B: re-paired AFTER the delivery read — the request carries the token read with it, never the new one', () => scenario(async (send) => {
  levent.mode = 'down';
  const e = event();
  await report(send, e);
  goUp();
  // A second token lookup after the check is exactly the defect: re-pair on one, if it ever happens.
  const restore = onRead(['apiBaseUrl', 'apiToken'], rePairToB);
  const release = holdRequest('/api/starlink/operations/events', async () => rePairToB());
  release();
  try {
    await trigger(send);
    await settle();
  } finally {
    restore();
  }
  const attempts = (levent.sent || []).filter((r) => r.eventId === e.eventId);
  assert.deepEqual(attempts.map((r) => r.authorization), [asA]);
  assert.deepEqual(sentWith(asB), [], 'a request of the last pairing picked up the new token');
  assert.ok(levent.rows.has(e.eventId));
}));

await check('C: Unpair during delivery — the old event is never delivered under the next pairing', () => scenario(async (send) => {
  levent.mode = 'down';
  const e = event();
  await report(send, e);
  goUp();
  // The read lands between Unpair's two writes: no token yet, the old marker still.
  const restore = onRead(DELIVERY_READ, async () => { delete store.apiToken; });
  try {
    await trigger(send);
  } finally {
    restore();
  }
  assert.ok(!levent.rows.has(e.eventId));
  assert.deepEqual(levent.sent, [], 'something was sent with no token to send it with');
  store.opsPairingEpoch = 'pairing-after-unpair'; // Unpair's second write
  rePairToB();
  await report(send, event());
  assert.ok(!(levent.sent || []).some((r) => r.eventId === e.eventId), 'the old event was sent after Unpair');
  assert.ok(!outbox().some((x) => x.body.event_id === e.eventId));
}));

await check('D: a token expiring on a request already out does not unpair the NEXT person, or drop their events', () => scenario(async (send) => {
  levent.mode = 'down';
  const e = event();
  await report(send, e);
  goUp();
  const b = event();
  const release = holdRequest('/api/starlink/operations/events', async () => {
    rePairToB();
    // B's own event, filed while A's request is still out.
    void report(send, b);
  });
  // A's captured token is answered 401 token_expired after the re-pair.
  const real = levent.fetch.bind(levent);
  const expired = respond(401, { code: 'token_expired' });
  levent.fetch = async (url, init) => {
    const answer = await real(url, init);
    return new URL(url).pathname === '/api/starlink/operations/events' && init.headers.Authorization === asA ? expired : answer;
  };
  release();
  await trigger(send);
  await settle();
  levent.fetch = real;
  assert.deepEqual((levent.sent || []).filter((r) => r.eventId === e.eventId).map((r) => r.authorization), [asA]);
  assert.equal(store.apiToken, TOKEN_B, 'an old token\'s expiry unpaired the next person');
  assert.equal(store.opsPairingEpoch, 'pairing-B');
  await report(send, event());
  assert.ok(levent.rows.has(b.eventId), 'the next person\'s own event was lost');
  assert.deepEqual(sentWith(asB).filter((r) => r.eventId === e.eventId), []);
  assert.ok(!outbox().some((x) => x.body.event_id === e.eventId));
}));

await check('D: an expired token with no re-pair still ends the pairing (control)', () => scenario(async (send) => {
  levent.mode = 'down';
  await report(send, event());
  const real = levent.fetch.bind(levent);
  levent.fetch = async () => respond(401, { code: 'token_expired' });
  await send({ type: 'opsReportEvent', event: event() });
  levent.fetch = real;
  assert.equal(store.apiToken, undefined);
  assert.notEqual(store.opsPairingEpoch, 'pairing-1');
}));

await check('E: B\'s new event is untouched by A\'s completion arriving after the re-pair', () => scenario(async (send) => {
  levent.mode = 'down';
  const a = event();
  await report(send, a);
  goUp();
  const b = event();
  const release = holdRequest('/api/starlink/operations/events', async () => { rePairToB(); void report(send, b); });
  const flushing = trigger(send);
  await settle();
  release();
  await flushing;
  await settle();
  await report(send, event());
  const byId = (id) => (levent.sent || []).filter((r) => r.eventId === id).map((r) => r.authorization);
  assert.deepEqual(byId(a.eventId), [asA], 'A\'s event went out as somebody else');
  assert.deepEqual(byId(b.eventId), [asB]);
  assert.ok(levent.rows.has(b.eventId));
  assert.deepEqual(outbox(), []);
}));

await check('F: a worker restart under the SAME pairing delivers the waiting event with that pairing\'s token', () => scenario(async (send) => {
  levent.mode = 'down';
  const e = event();
  await report(send, e);
  goUp();
  advance(60 * 1000);
  await startWorker();
  await settle();
  assert.deepEqual((levent.sent || []).filter((r) => r.eventId === e.eventId).map((r) => r.authorization), [asA]);
  assert.ok(levent.rows.has(e.eventId));
}));

await check('an old pairing\'s event still in its backoff is dropped at the next idle flush, not when it falls due', () => scenario(async (send) => {
  levent.mode = 'down';
  const e = event();
  await report(send, e);
  goUp();
  rePairToB();
  // An idle moment (the menu's capabilities call): only DUE events are delivered, and this one is not.
  await send({ type: 'opsCapabilities' });
  await settle();
  assert.deepEqual(outbox(), [], 'the last person\'s event waited on for its backoff');
  assert.deepEqual(levent.sent.filter((r) => r.eventId), []);
}));

// ---- 7. the automatic sync after an operation, across a re-pair ------------------------------

await check('a re-pair while the automatic sync delivers its operation\'s event: neither goes out as the new person', () => scenario(async (send) => {
  const LINE = 'SL-DF-9862000-72';
  levent.mode = 'down';
  const e = event({ serviceLineId: LINE });
  await report(send, e);
  goUp();
  await send({ type: 'opsAutoSync', action: 'enqueue', request: { serviceLineId: LINE, correlationId: e.correlationId, operation: 'service_pause' } });
  const claim = (await send({ type: 'opsAutoSync', action: 'claim' })).answer;
  const snapshot = { snapshot_version: 1, client_operation_id: newId(), correlation_id: e.correlationId, extension_version: '0.8.2',
    observed_at: '2026-09-27T12:00:00Z', account: {}, alias_evidence: [], service_line: null, billing: null, billing_contacts: null, read_errors: [] };

  // The sync flushes the operation's event first; the browser is paired to B during that delivery.
  const release = holdRequest('/api/starlink/operations/events', async () => rePairToB());
  release();
  const res = await send({ type: 'opsProviderSync', snapshot, autoSync: { serviceLineId: LINE, token: claim.token } });
  assert.equal(res.error, 'auto_sync_superseded');
  assert.deepEqual(sentWith(asB), [], 'a request of the last pairing carried the new token');
  assert.equal(levent.syncs.length, 0, 'the last person\'s sync went out');
  assert.deepEqual((levent.sent || []).filter((r) => r.eventId === e.eventId).map((r) => r.authorization), [asA]);

  // B works as B.
  const mine = event({ serviceLineId: LINE });
  await report(send, mine);
  await send({ type: 'opsAutoSync', action: 'enqueue', request: { serviceLineId: LINE, correlationId: mine.correlationId, operation: 'service_pause' } });
  const bClaim = (await send({ type: 'opsAutoSync', action: 'claim' })).answer;
  assert.equal(bClaim.correlationId, mine.correlationId, 'B was handed the last person\'s sync');
  const bRes = await send({ type: 'opsProviderSync', snapshot: { ...snapshot, client_operation_id: newId(), correlation_id: mine.correlationId },
    autoSync: { serviceLineId: LINE, token: bClaim.token } });
  assert.equal(bRes.ok, true);
  assert.deepEqual(sentWith(asB).map((r) => r.route), ['/api/starlink/operations/events', '/api/starlink/operations/provider-sync']);
}));

await check('the same, with the re-pair landing before the delivery read: no event, no sync, nothing as B', () => scenario(async (send) => {
  const LINE = 'SL-DF-9862000-72';
  levent.mode = 'down';
  const e = event({ serviceLineId: LINE });
  await report(send, e);
  goUp();
  await send({ type: 'opsAutoSync', action: 'enqueue', request: { serviceLineId: LINE, correlationId: e.correlationId, operation: 'service_pause' } });
  const claim = (await send({ type: 'opsAutoSync', action: 'claim' })).answer;
  const restore = onRead(DELIVERY_READ, rePairToB);
  let res;
  try {
    res = await send({ type: 'opsProviderSync', autoSync: { serviceLineId: LINE, token: claim.token },
      snapshot: { snapshot_version: 1, client_operation_id: newId(), correlation_id: e.correlationId } });
  } finally {
    restore();
  }
  assert.equal(res.error, 'auto_sync_superseded');
  assert.deepEqual(levent.sent || [], [], 'something of the last pairing went out');
  assert.deepEqual(outbox(), []);
}));

if (failures.length > 0) {
  console.error(`\n${failures.length} event-outbox case(s) failed`);
  process.exit(1);
}

console.log(`\n${passed} cases passed`);
