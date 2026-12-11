/*
 * Who may change the pairing, and in what order — executed through the REAL
 * worker.
 *
 * chrome.storage.local has no compare-and-swap. endPairing(expected) used to
 * read the marker, find it still A's, and remove the token in a later call; a
 * pairing B written in between lost ITS token to A's expiry. The worker now
 * owns every write of the token and the marker through one chain, and
 * options.js asks by message. These cases put the other mutation exactly in
 * the gap — after a check, before the writes — and fail if any of them runs
 * outside the chain.
 *
 * background.js is loaded with a stubbed `chrome` whose storage yields on
 * every call and keeps a log of which write put the token and marker there.
 * A second import over the same storage is a restarted browser.
 *
 * Called by `UnifiedExtensionPackageTest`, which fails if this exits non-zero.
 *
 * argv: <path to the extension directory>
 */

import { strict as assert } from 'node:assert';
import { pathToFileURL } from 'node:url';
import path from 'node:path';

const dir = process.argv[2];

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

const EXT = 'fhkdgaoppgkccolanmbiifjhfehneihb';
const TOKEN_A = 'levent-bearer-token-employee-a-0123456789';
const TOKEN_B = 'levent-bearer-token-employee-b-9876543210';
const TOKEN_C = 'levent-bearer-token-employee-c-5555555555';
const LEGACY = '42|legacyIssuedByArtisanTokenValue0123456789';
const tick = () => new Promise((r) => setImmediate(r));
const settle = async () => { for (let i = 0; i < 60; i++) await tick(); };

// ---- storage that yields, and remembers which write put the token there -------------------

let store;
/** The marker the LAST token write stored beside it — a token must never sit with another. */
let tokenWrite;
/** Every state storage passed through, after each write — what a read at that moment would see. */
let states = [];
const remember = () => states.push({ token: store.apiToken, marker: store.opsPairingEpoch });
const area = {
  get: async (keys) => {
    const list = keys === null || keys === undefined ? Object.keys(store) : Array.isArray(keys) ? keys : [keys];
    const out = {};
    for (const key of list) if (key in store) out[key] = structuredClone(store[key]);
    await tick();
    return out;
  },
  set: async (items) => {
    await tick();
    for (const [k, v] of Object.entries(items)) store[k] = structuredClone(v);
    if ('apiToken' in items) tokenWrite = { token: items.apiToken, marker: items.opsPairingEpoch };
    remember();
  },
  remove: async (keys) => {
    await tick();
    for (const k of Array.isArray(keys) ? keys : [keys]) delete store[k];
    remember();
  },
};
const realGet = area.get;

let listener = null;
globalThis.chrome = {
  runtime: {
    id: EXT,
    getURL: (p) => `chrome-extension://${EXT}/${p}`,
    onConnect: { addListener: () => {} }, onMessage: { addListener: (fn) => { listener = fn; } },
    getManifest: () => ({ version: '0.8.2' }),
  },
  storage: { local: area, session: area, onChanged: { addListener: () => {} } },
  permissions: { contains: async () => true },
  tabs: { create: async () => ({}) },
};

/** LEVANT: records which token each event came with; answers as told. */
const levent = { sent: [], answer: () => ({ status: 201, json: { recorded: true } }) };
globalThis.fetch = async (url, init) => {
  const route = new URL(url).pathname;
  levent.sent.push({ route, authorization: init.headers.Authorization });
  const { status, json } = route === '/api/starlink/operations/events' ? await levent.answer() : { status: 200, json: {} };
  return { ok: status >= 200 && status < 300, status, json: async () => json };
};

let instance = 0;
let handle;
async function startWorker() {
  instance++;
  await import(`${pathToFileURL(path.join(dir, 'background.js')).href}?worker=${instance}`);
  handle = listener;
  await settle();
}
const send = (message, sender) => new Promise((resolve) => {
  const keep = handle(message, sender, resolve);
  if (keep !== true) resolve(undefined);
});

const OPTIONS_URL = `chrome-extension://${EXT}/options.html`;
const OPTIONS = { id: EXT, url: OPTIONS_URL, tab: { url: OPTIONS_URL } }; // open_in_tab: true
const STARLINK = { id: EXT, url: 'https://starlink.com/account/home', tab: { url: 'https://starlink.com/account/home' } };
const POPUP = { id: EXT, url: `chrome-extension://${EXT}/popup.html` };
const OTHER_EXTENSION = { id: 'aaaabbbbccccddddeeeeffffgggghhhh', url: 'chrome-extension://aaaabbbbccccddddeeeeffffgggghhhh/options.html' };

const pair = (token, sender = OPTIONS) => send({ type: 'pairingSetToken', token }, sender);
const unpair = (sender = OPTIONS) => send({ type: 'pairingClear' }, sender);

let seq = 0;
const uuid = () => `c0ffee00-0000-4000-8000-${String(++seq).padStart(12, '0')}`;
const operation = () => send({ type: 'opsReportEvent', event: {
  eventId: uuid(), occurredAt: '2026-09-28T20:00:00.000Z', correlationId: uuid(), operation: 'service_pause',
  source: 'extension_action', result: 'success', serviceLineId: 'SL-DF-9862000-72', details: { http_status: 200 },
} }, STARLINK);

/** Paired as A, nothing else going on. */
async function pairedAsA() {
  store = { apiBaseUrl: 'https://levent.test', apiToken: TOKEN_A, opsPairingEpoch: 'pairing-A' };
  tokenWrite = { token: TOKEN_A, marker: 'pairing-A' };
  states = [];
  levent.sent = [];
  levent.answer = () => ({ status: 201, json: { recorded: true } });
  area.get = realGet;
}

/** The token and the marker in storage came from ONE write — or there is no token. */
function assertWhole(message) {
  if (store.apiToken === undefined) return;
  assert.equal(tokenWrite.token, store.apiToken, message);
  assert.equal(store.opsPairingEpoch, tokenWrite.marker, `${message}: the token sits beside another write's marker`);
}

/**
 * The first time the worker reads the marker ALONE after `arm()`, run `during`
 * without waiting for it — after the read was taken, before its answer is
 * used. That read is endPairing's check.
 */
let armed = false;
function onMarkerCheck(during) {
  area.get = async (keys) => {
    const answer = await realGet(keys);
    if (armed && keys === 'opsPairingEpoch') {
      armed = false;
      area.get = realGet;
      during();
    }
    return answer;
  };
}

await pairedAsA();
await startWorker();

// ---- the exact race: A's token expires while B pairs ------------------------------------

await check('A: B pairs AFTER A\'s expiry passed its check, before its writes — B keeps B\'s token', async () => {
  await pairedAsA();
  let pairingB = null;
  levent.answer = () => { armed = true; return { status: 401, json: { code: 'token_expired' } }; };
  onMarkerCheck(() => { pairingB = pair(TOKEN_B); });
  await operation();
  await settle();
  assert.ok(pairingB, 'the race was never staged: endPairing made no marker check');
  assert.deepEqual(await pairingB, { ok: true });
  await settle();
  assert.equal(store.apiToken, TOKEN_B, 'A\'s expiry removed the newly paired employee\'s token');
  assertWhole('B\'s pairing');
});

await check('A: B pairs BEFORE A\'s expiry checks — the expiry sees another pairing and changes nothing', async () => {
  await pairedAsA();
  levent.answer = async () => {
    assert.deepEqual(await pair(TOKEN_B), { ok: true });
    return { status: 401, json: { code: 'token_expired' } };
  };
  await operation();
  await settle();
  assert.equal(store.apiToken, TOKEN_B);
  assertWhole('B\'s pairing');
});

await check('A: control — with nobody pairing, the expired token still ends its own pairing', async () => {
  await pairedAsA();
  levent.answer = () => ({ status: 401, json: { code: 'token_expired' } });
  await operation();
  await settle();
  assert.equal(store.apiToken, undefined);
  assert.notEqual(store.opsPairingEpoch, 'pairing-A');
});

await check('C: a legacy key saved in the same gap is not removed by the old expiry either', async () => {
  await pairedAsA();
  let saving = null;
  levent.answer = () => { armed = true; return { status: 401, json: { code: 'token_expired' } }; };
  onMarkerCheck(() => { saving = pair(LEGACY); });
  await operation();
  await settle();
  assert.deepEqual(await saving, { ok: true });
  await settle();
  assert.equal(store.apiToken, LEGACY);
  assertWhole('the legacy key');
});

// ---- the other orderings ----------------------------------------------------------------

await check('B: Unpair and Pair at the same moment — serialized, whole, never a token beside another write\'s marker', async () => {
  await pairedAsA();
  const [cleared, paired] = await Promise.all([unpair(), pair(TOKEN_B)]);
  assert.deepEqual(cleared, { ok: true });
  assert.deepEqual(paired, { ok: true });
  // Unpair asked first, so it ran first: B is paired, whole.
  assert.equal(store.apiToken, TOKEN_B);
  assertWhole('Unpair then Pair');

  await pairedAsA();
  await Promise.all([pair(TOKEN_B), unpair()]);
  assert.equal(store.apiToken, undefined, 'Pair then Unpair left a token');
  assert.notEqual(store.opsPairingEpoch, tokenWrite.marker, 'Unpair left the pairing\'s marker in place');
});

await check('D: two Pairs at once — the later wins completely, its token with its own marker', async () => {
  await pairedAsA();
  await Promise.all([pair(TOKEN_B), pair(TOKEN_C)]);
  assert.equal(store.apiToken, TOKEN_C);
  assertWhole('the later pairing');
});

await check('the first marker of an install that predates it cannot overwrite a pairing written meanwhile', async () => {
  await pairedAsA();
  delete store.opsPairingEpoch;
  let pairingB = null;
  armed = true;
  onMarkerCheck(() => { pairingB = pair(TOKEN_B); });
  // Anything that needs the marker creates it: here, the queue's next-due question.
  await send({ type: 'opsAutoSync', action: 'nextDue' }, STARLINK);
  await pairingB;
  await settle();
  assert.equal(store.apiToken, TOKEN_B);
  assertWhole('B\'s pairing beside a first marker');
});

await check('E: a worker restart keeps the pairing whole, and events go out with its token', async () => {
  await pairedAsA();
  assert.deepEqual(await pair(TOKEN_B), { ok: true });
  const marker = store.opsPairingEpoch;
  await startWorker();
  await operation();
  await settle();
  assert.equal(store.opsPairingEpoch, marker, 'the restart changed the pairing');
  assert.deepEqual(levent.sent.map((r) => r.authorization), [`Bearer ${TOKEN_B}`]);
});

// ---- who may ask --------------------------------------------------------------------------

await check('F: a Starlink content script cannot pair, re-pair or unpair — nor may any page but the options page', async () => {
  await pairedAsA();
  for (const sender of [STARLINK, POPUP, OTHER_EXTENSION, { ...STARLINK, url: `https://starlink.com/x?next=${OPTIONS_URL}` }, {}]) {
    assert.deepEqual(await pair(TOKEN_B, sender), { ok: false, error: 'forbidden' }, JSON.stringify(sender));
    assert.deepEqual(await unpair(sender), { ok: false, error: 'forbidden' }, JSON.stringify(sender));
  }
  assert.equal(store.apiToken, TOKEN_A);
  assert.equal(store.opsPairingEpoch, 'pairing-A');
});

await check('G: the options page pairs and unpairs through the worker; nothing it sends back carries the token', async () => {
  await pairedAsA();
  const paired = await pair(TOKEN_B);
  assert.deepEqual(paired, { ok: true });
  assert.ok(!JSON.stringify(paired).includes(TOKEN_B));
  assert.equal(store.apiToken, TOKEN_B);
  assert.notEqual(store.opsPairingEpoch, 'pairing-A', 'a new token kept the old pairing');
  assertWhole('the options page\'s pairing');
  assert.deepEqual(await unpair(), { ok: true });
  assert.equal(store.apiToken, undefined);
});

await check('Unpair and an expiry never pass through a state where the old token sits under a NEW marker', async () => {
  // A read in that state would send the old person's token for an event made after the change.
  const bad = (seen) => seen.filter((st) => st.token === TOKEN_A && st.marker !== 'pairing-A');
  await pairedAsA();
  await unpair();
  assert.ok(states.length >= 2, 'Unpair wrote nothing');
  assert.deepEqual(bad(states), [], 'Unpair');
  await pairedAsA();
  levent.answer = () => ({ status: 401, json: { code: 'token_expired' } });
  await operation();
  await settle();
  assert.equal(store.apiToken, undefined, 'the expiry never ran');
  assert.deepEqual(bad(states), [], 'the expiry');
});

await check('G: a token that is not one — too short, too long, or able to end a header line — is refused unwritten', async () => {
  await pairedAsA();
  for (const token of ['short', 'x'.repeat(201), `${TOKEN_B}\r\nX-Evil: 1`, `${TOKEN_B} `, 42, null, undefined]) {
    assert.deepEqual(await pair(token), { ok: false, error: 'invalid_token' }, String(token));
  }
  assert.equal(store.apiToken, TOKEN_A);
  assert.equal(store.opsPairingEpoch, 'pairing-A');
});

if (failures.length > 0) {
  console.error(`\n${failures.length} pairing-mutation case(s) failed`);
  process.exit(1);
}

console.log(`\n${passed} cases passed`);
