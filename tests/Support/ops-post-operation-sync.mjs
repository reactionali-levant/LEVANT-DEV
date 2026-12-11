/*
 * The automatic post-operation LEVANT sync, executed.
 *
 * A successful Starlink operation used to get one sync attempt, and every way
 * it could miss was handed to the employee as «اضغط مزامنة LEVANT» — which is
 * how a real reactivation left LEVANT wrong until somebody pressed it
 * (2026-09-28). This drives the real tab runner (ops/post-operation-sync.js)
 * and the real reactivation flow against the REAL worker queue
 * (auto-sync-queue.js) — one queue shared by every simulated page, as the
 * worker is — over a storage that snapshots on read and yields, the
 * interleaving that loses updates. Several pages here are several Starlink
 * tabs; a new queue over the same storage is a restarted browser.
 *
 * Called by `UnifiedExtensionPackageTest`, which fails if this exits non-zero.
 *
 * argv: <path to the extension directory>
 */

import { strict as assert } from 'node:assert';
import { pathToFileURL } from 'node:url';
import path from 'node:path';

const dir = process.argv[2];
for (const file of ['strings.js', 'ops/line-state.js', 'ops/reactivation.js', 'ops/operation-events.js', 'ops/reactivation-flow.js', 'ops/plan-change.js',
  'ops/provider-snapshot.js', 'ops/data-block-change.js', 'ops/post-operation-sync.js']) {
  await import(pathToFileURL(path.join(dir, file)).href);
}
const Q = await import(pathToFileURL(path.join(dir, 'auto-sync-queue.js')).href);
const P = globalThis.OPS_POST_SYNC;
const X = globalThis.OPS_REACTIVATION;
const F = globalThis.OPS_REACTIVATION_FLOW;
const PC = globalThis.OPS_PLAN_CHANGE;
const E = globalThis.OPS_OPERATION_EVENTS;
const DB = globalThis.OPS_DATA_BLOCK_CHANGE;
assert.ok(P, 'post-operation-sync.js did not publish OPS_POST_SYNC');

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

const SL = 'SL-DF-9862480-53118-63';
const OTHER_SL = 'SL-DF-1111111-22222-33';
const REF = '6b2e4f7a-7bd3-417c-a294-c425d1c9860d';
const PID = 'cy-consumer-subscription-mini-mobile-regional-increased-0526';
const CORR = 'c0ffee00-0000-4000-8000-000000000001';
const CORR2 = 'c0ffee00-0000-4000-8000-000000000002';
const START = Date.parse('2026-09-28T20:00:00Z');
const EFFECTIVE = '2026-10-26T00:00:00Z';
const EFFECT_DUE = Date.parse(EFFECTIVE) + Q.EFFECT_MARGIN_MS;
const FAST = 15000;
const tick = () => new Promise((r) => setImmediate(r));
const settleTicks = async () => { for (let i = 0; i < 30; i++) await tick(); };

// ---- the answers a sync can get -------------------------------------------------------------

const answered = (outcome = 'safe_provider_update', ok = true) => ({
  answered: true, view: { ok, text: outcome }, response: { ok: true, result: { outcome, success: ok } },
});
const refused = (error, { retryable = false, status = 409 } = {}) => ({
  answered: false, view: { ok: false, text: error }, response: { ok: false, error, retryable, status },
});
const EVENT_PENDING = refused('operation_event_pending');
const NETWORK = refused('network', { retryable: true, status: null });

// ---- a world: storage that outlives everything, a clock, and the worker's queue --------------

function world() {
  const memory = {};
  const clock = { now: START };
  let n = 0;
  const storage = {
    get: async (key) => { const value = structuredClone(memory[key]); await tick(); return { [key]: value }; },
    set: async (items) => { await tick(); for (const [k, v] of Object.entries(items)) memory[k] = structuredClone(v); },
  };
  const w = { memory, clock, workerUp: true, marker: 'pairing-A' };
  /** A (re)started worker: nothing in memory, the same storage. */
  w.restartWorker = () => {
    w.queue = Q.createAutoSyncQueue({
      storage, now: () => clock.now, token: () => `c0ffee00-0000-4000-8000-${String(++n).padStart(12, '0')}`,
      pairing: async () => { await tick(); return w.marker; },
    });
  };
  w.restartWorker();
  w.entries = () => memory[Q.AUTO_SYNC_KEY] || {};
  return w;
}

/**
 * One Starlink page: its own timer and scripted answers; the worker's queue
 * reached as a message would reach it (null when the worker cannot be).
 */
function page(w, { answers = [], line = null, hang = false } = {}) {
  const calls = { syncs: [], refused: [], reads: 0, readEffects: [], scheduled: [], settled: [], dropped: [] };
  const script = [...answers];
  const ask = (fn) => async (arg) => (w.workerUp ? fn(arg) : null);
  const runner = P.create({
    queue: {
      enqueue: ask((r) => w.queue.enqueue(r)),
      claim: ask((r) => w.queue.claim(r)),
      report: ask((r) => w.queue.report(r)),
      settle: ask((r) => w.queue.settle(r)),
      nextDue: ask(async () => ({ nextDue: await w.queue.nextDue() })),
    },
    now: () => w.clock.now,
    sync: async ({ serviceLineId, correlationId, lease }) => {
      // The worker's gate, as handleOpsProviderSync applies it right before
      // the request: a live lease on an entry of the current pairing.
      if (!(await w.queue.holds(lease))) {
        calls.refused.push({ serviceLineId, correlationId });
        return { answered: false, view: { ok: false, text: 'superseded' }, response: { ok: false, error: 'auto_sync_superseded', retryable: false } };
      }
      calls.syncs.push({ serviceLineId, correlationId });
      if (hang) return new Promise(() => {}); // the tab closed mid-attempt: no answer, ever
      return script.length ? script.shift() : answered();
    },
    readLine: async (sl, effect) => {
      calls.reads++;
      calls.readEffects.push(effect ? effect.kind : null);
      const doc = typeof line === 'function' ? line() : line;
      if (doc instanceof Error) throw doc;
      return doc;
    },
    // As ops.js wires it: the effect's kind names whose read-back decides.
    proves: (proof, doc, kind) => {
      if (kind === 'data_blocks') return DB.observedChangeShown(proof, { serviceLine: doc, dataPool: doc.data_pool, observedAt: doc.observed_at });
      return kind === 'plan_changed'
        ? PC.verifyLine(doc, proof.subscriptionReferenceId, proof.productId, proof.timing === 'next_cycle' ? 'next_cycle' : 'immediate').verified
        : X.verify(doc, proof.subscriptionReferenceId, proof.productId, { fromStandby: proof.fromStandby }).verified;
    },
    schedule: (delay) => { calls.scheduled.push(delay); },
    settled: (claim, s, background) => { calls.settled.push({ claim, background }); },
    dropped: (claim, reason) => { calls.dropped.push(reason); },
  });
  return { sync: runner, calls, script };
}

const lineDoc = (active, extra = {}) => ({ content: { accountReferenceId: 'ACC-X', subscription: {
  subscriptionReferenceId: REF, productId: PID, active, endDate: active ? null : '2026-09-26T00:00:00+00:00', isStandby: false, ...extra,
} } });

// ---- the reactivation flow, wired to the durable sync as ops.js wires it ---------------------

const flowState = () => ({
  serviceLine: { content: { accountReferenceId: 'ACC-X', subscription: {
    subscriptionReferenceId: REF, productId: PID, productDescription: 'Unlimited', active: false, endDate: '2026-09-26T00:00:00+00:00',
    canChangeService: true, canResumeService: false, isPaused: false, isSuspended: false, isStandby: false, isStandbyPending: false,
    consumeFromPool: true, dataPoolId: null, delayedDataPoolId: null, delayedProductId: null, pendingActivation: false,
  } } },
  changeOptions: { content: {
    currentProduct: { productId: PID, isStandby: false, deprecatedInFavorOfProductReferenceId: null, isoCurrencyCode: 'EUR' },
    pendingProduct: null,
    changeOptions: [{ productResponse: { productId: PID }, variants: [{ effectiveTimestamp: null, dataBlocks: [], oneTimeAmount: 0, recurringAmount: 95, immediateCharges: [],
      recurringCharges: [{ amount: 95, isoCurrencyCode: 'EUR', transactionType: 0, effectiveTimestamp: '2026-10-26T00:00:00+00:00' }] }] }],
  } },
  demandSurcharge: { isValid: true, content: { price: { value: 0, currencyCode: { isoString: 'USD' } } } },
  paymentMethod: { content: { type: 'card' } },
  paymentMethodFailed: false,
});

/** Mirrors ops.js's autoSyncView: the shape every button renders. */
const view = (outcome) => {
  if (outcome.state === 'synced') return { answered: true, queued: false, view: outcome.sync.view };
  if (outcome.state === 'pending') return { answered: false, queued: true, view: { ok: true, text: 'queued' } };
  return { answered: false, queued: false, view: { ok: false, text: 'failed' } };
};

async function reactivate(w, pg, { verified = true, sent = { reached: true, status: 200, json: { errors: [], warnings: [], information: [], isValid: true } }, answer = (a) => a[0] } = {}) {
  const calls = { writes: 0, reports: [] };
  const outcome = await F.run({
    serviceLineId: SL, currentServiceLineId: () => SL, recentlyReactivated: async () => false, setGuard: async () => {},
    readState: async () => flowState(), now: () => w.clock.now,
    confirm: async ({ choices }) => answer(choices), recordContext: async () => ({}),
    send: async () => { calls.writes++; return sent; },
    verify: async () => (verified ? { verified: true, reason: null } : { verified: false, reason: 'not_active' }),
    report: async (e) => { calls.reports.push(e); return { ok: true }; },
    rememberCorrelation: async () => {}, newId: () => CORR, progress: () => {},
    // As ops.js wires them.
    sync: async (correlationId) => view(await pg.sync.request({ serviceLineId: SL, correlationId, operation: 'service_reactivate' })),
    followUp: async (correlationId, proof) => view(await pg.sync.request({
      serviceLineId: SL, correlationId, operation: 'service_reactivate', syncNow: false, effect: { kind: 'reactivated', proof },
    })),
  });
  return { outcome, calls };
}

// ---- A / I. a successful reactivation syncs by itself ------------------------------------

await check('A/I: a verified reactivation records its event, then syncs LEVANT at once — fresh, pinned, correlated', async () => {
  const w = world();
  const pg = page(w);
  const { outcome, calls } = await reactivate(w, pg);
  assert.equal(outcome.state, 'verified');
  assert.equal(outcome.sync.answered, true, 'LEVANT update path not reached');
  assert.equal(calls.reports.length, 1);
  assert.equal(calls.reports[0].result, 'success', 'the event was not recorded first');
  assert.deepEqual(pg.calls.syncs, [{ serviceLineId: SL, correlationId: CORR }]);
  assert.deepEqual(w.entries(), {}, 'a finished sync was left behind');
  assert.equal(calls.writes, 1);
});

// ---- B. the event still queued: held, then retried by itself ----------------------------

await check('B: the operation event still queued holds the sync; once it arrives the retry completes, with no click', async () => {
  const w = world();
  const pg = page(w, { answers: [EVENT_PENDING, answered()] });
  const { outcome } = await reactivate(w, pg);
  assert.equal(outcome.sync.queued, true, 'the held sync was not kept');
  assert.equal(w.entries()[SL].correlationId, CORR);
  assert.equal(pg.calls.scheduled.at(-1), FAST, 'no retry was armed for when it falls due');

  w.clock.now += FAST;
  const results = await pg.sync.resume();
  assert.equal(results[0].state, 'synced');
  assert.equal(pg.calls.syncs.length, 2);
  assert.deepEqual(w.entries(), {});
  assert.equal(pg.calls.settled.at(-1).background, true, 'the later success was not announced');
});

// ---- C. a transient failure is retried; the write happens once ---------------------------

await check('C: a sync lost to the network after a successful write is kept and retried — one Starlink write', async () => {
  const w = world();
  const pg = page(w, { answers: [NETWORK, refused('internal_error', { retryable: true, status: 503 }), answered()] });
  const { outcome, calls } = await reactivate(w, pg);
  assert.equal(outcome.sync.queued, true);
  w.clock.now += FAST;
  assert.equal((await pg.sync.resume())[0].state, 'pending', 'a 503 is also "not now"');
  w.clock.now += 30000;
  assert.equal((await pg.sync.resume())[0].state, 'synced');
  assert.equal(calls.writes, 1, 'a retry repeated the Starlink write');
  assert.equal(pg.calls.syncs.length, 3);
});

await check('a retry waits for its backoff: an early resume does nothing', async () => {
  const w = world();
  const pg = page(w, { answers: [NETWORK] });
  await pg.sync.request({ serviceLineId: SL, correlationId: CORR });
  w.clock.now += FAST - 1000;
  assert.deepEqual(await pg.sync.resume(), []);
  assert.equal(pg.calls.syncs.length, 1, 'LEVANT was hammered');
});

// ---- several tabs at once, through the one worker queue ----------------------------------

await check('race A: two tabs keep syncs for DIFFERENT lines at the same moment — both are kept', async () => {
  const w = world();
  const a = page(w, { answers: [NETWORK] });
  const b = page(w, { answers: [NETWORK] });
  await Promise.all([
    a.sync.request({ serviceLineId: SL, correlationId: CORR, operation: 'service_reactivate' }),
    b.sync.request({ serviceLineId: OTHER_SL, correlationId: CORR2, operation: 'service_pause' }),
  ]);
  assert.deepEqual(Object.keys(w.entries()).sort(), [OTHER_SL, SL].sort());
});

await check('race B: two tabs keep a sync for the SAME line at once — one entry, the later operation', async () => {
  const w = world();
  const a = page(w, { hang: true });
  const b = page(w, { hang: true });
  void a.sync.request({ serviceLineId: SL, correlationId: CORR });
  void b.sync.request({ serviceLineId: SL, correlationId: CORR2 });
  await settleTicks();
  assert.deepEqual(Object.keys(w.entries()), [SL]);
  assert.equal(w.entries()[SL].correlationId, CORR2);
});

await check('race C: two tabs resume with one due sync — exactly one LEVANT sync runs', async () => {
  const w = world();
  const first = page(w, { answers: [NETWORK] });
  await first.sync.request({ serviceLineId: SL, correlationId: CORR });
  w.clock.now += FAST;
  const a = page(w);
  const b = page(w);
  const [ra, rb] = await Promise.all([a.sync.resume(), b.sync.resume()]);
  assert.equal(a.calls.syncs.length + b.calls.syncs.length, 1, 'both tabs synced the line');
  assert.equal(ra.length + rb.length, 1);
  assert.deepEqual(w.entries(), {});
});

await check('race D/E: one tab finishes a line while another keeps a new one — the new one is never lost', async () => {
  const w = world();
  const first = page(w, { answers: [NETWORK] });
  await first.sync.request({ serviceLineId: SL, correlationId: CORR });
  w.clock.now += FAST;
  const resumer = page(w);
  const operator = page(w, { answers: [NETWORK] });
  await Promise.all([
    resumer.sync.resume(),
    operator.sync.request({ serviceLineId: OTHER_SL, correlationId: CORR2 }),
  ]);
  assert.deepEqual(Object.keys(w.entries()), [OTHER_SL]);
});

await check('race F: an older attempt finishing late cannot delete a newer operation on the line', async () => {
  const w = world();
  let release;
  const slow = page(w);
  // The first attempt is slow; a newer operation arrives on the same line meanwhile.
  slow.script.push(new Promise((r) => { release = r; }).then(() => answered()));
  const older = slow.sync.request({ serviceLineId: SL, correlationId: CORR });
  await settleTicks();
  const newer = page(w, { answers: [NETWORK] });
  await newer.sync.request({ serviceLineId: SL, correlationId: CORR2, operation: 'service_pause' });
  release();
  await older;
  assert.equal(w.entries()[SL]?.correlationId, CORR2, 'the older attempt\'s answer deleted the newer operation');
});

// ---- tabs closing, navigating, the browser restarting ------------------------------------

await check('a tab that closes mid-attempt: its lease lapses and an open tab — armed for that moment — takes over', async () => {
  const w = world();
  const closing = page(w, { hang: true });
  void closing.sync.request({ serviceLineId: SL, correlationId: CORR });
  await settleTicks();
  assert.equal(closing.calls.syncs.length, 1);

  const open = page(w);
  assert.deepEqual(await open.sync.resume(), [], 'a live lease was ignored');
  assert.equal(open.calls.scheduled.at(-1), Q.LEASE_MS, 'the open tab did not wait out the lease');
  w.clock.now += Q.LEASE_MS;
  const results = await open.sync.resume();
  assert.equal(results[0].state, 'synced');
  assert.deepEqual(open.calls.syncs, [{ serviceLineId: SL, correlationId: CORR }]);
  assert.deepEqual(w.entries(), {});
});

await check('every Starlink tab closed: nothing runs; the next Starlink page finishes it — fresh, same correlation', async () => {
  const w = world();
  const gone = page(w, { answers: [NETWORK] });
  await gone.sync.request({ serviceLineId: SL, correlationId: CORR });
  // Three hours with no Starlink page: no page, no timer, no request.
  w.clock.now += 3 * 60 * 60 * 1000;
  assert.equal(gone.calls.syncs.length, 1);
  const next = page(w);
  assert.equal((await next.sync.resume())[0].state, 'synced');
  assert.deepEqual(next.calls.syncs, [{ serviceLineId: SL, correlationId: CORR }]);
});

await check('a browser restart: the kept sync survives in storage; the dead page\'s lease does not block it', async () => {
  const w = world();
  const dead = page(w, { hang: true });
  void dead.sync.request({ serviceLineId: SL, correlationId: CORR });
  await settleTicks();
  assert.ok(w.entries()[SL].lease, 'the attempt held no lease');
  w.restartWorker(); // a new worker, nothing in memory, the same storage
  w.clock.now += 5 * 60 * 1000;
  const after = page(w);
  assert.equal((await after.sync.resume())[0].state, 'synced');
  assert.deepEqual(w.entries(), {});
});

await check('a now-sync nobody could run for a day is dropped at the next page, unsynced', async () => {
  const w = world();
  const gone = page(w, { answers: [NETWORK] });
  await gone.sync.request({ serviceLineId: SL, correlationId: CORR });
  w.clock.now += Q.NOW_MAX_AGE_MS + 1;
  const next = page(w);
  assert.deepEqual(await next.sync.resume(), []);
  assert.equal(next.calls.syncs.length, 0);
  assert.deepEqual(w.entries(), {});
});

await check('the worker unreachable: the page is told, never shown a sync as kept', async () => {
  const w = world();
  w.workerUp = false;
  const pg = page(w);
  assert.equal((await pg.sync.request({ serviceLineId: SL, correlationId: CORR })).state, 'unavailable');
  assert.equal(pg.calls.syncs.length, 0);
});

// ---- the pairing: a kept sync is the last person's, and dies with their pairing ------------

await check('re-paired between the claim and the sync: nothing is sent, nothing reported, and the entry is gone', async () => {
  const w = world();
  const pg = page(w);
  // The claim happens, then the browser is re-paired before the sync goes out.
  const realClaim = w.queue.claim;
  w.queue.claim = async (arg) => { const c = await realClaim(arg); w.marker = 'pairing-B'; return c; };
  const r = await pg.sync.request({ serviceLineId: SL, correlationId: CORR, operation: 'service_reactivate' });
  w.queue.claim = realClaim;
  assert.equal(r.state, 'superseded');
  assert.deepEqual(pg.calls.syncs, [], 'the last person\'s sync was sent under the new pairing');
  assert.equal(pg.calls.refused.length, 1);
  const next = page(w);
  assert.deepEqual(await next.sync.resume(), []);
  assert.deepEqual(w.entries(), {});
});

await check('the next person to pair never runs the last person\'s kept sync — not now, not after a restart', async () => {
  const w = world();
  const gone = page(w, { answers: [NETWORK] });
  await gone.sync.request({ serviceLineId: SL, correlationId: CORR, operation: 'service_reactivate' });
  w.marker = 'pairing-B';
  w.restartWorker();
  w.clock.now += FAST;
  const next = page(w);
  assert.deepEqual(await next.sync.resume(), []);
  assert.deepEqual(next.calls.syncs, []);
  assert.deepEqual(next.calls.scheduled, [null], 'the new person was armed for the last person\'s sync');
  assert.deepEqual(w.entries(), {});
});

await check('a scheduled stop made under the last pairing is not synced at its date under the next', async () => {
  const w = world();
  const pg = page(w, { line: () => lineDoc(false) });
  await pg.sync.request({ serviceLineId: SL, correlationId: CORR, operation: 'service_pause', effect: { kind: 'stopped', effectiveAt: EFFECTIVE } });
  assert.equal(pg.calls.syncs.length, 1);
  w.marker = 'pairing-B';
  w.clock.now = EFFECT_DUE;
  const next = page(w, { line: () => lineDoc(false) });
  assert.deepEqual(await next.sync.resume(), []);
  assert.equal(next.calls.reads, 0, 'the old stop was even read for');
  assert.deepEqual(next.calls.syncs, []);
});

await check('the same pairing after a restart resumes normally (control)', async () => {
  const w = world();
  const gone = page(w, { answers: [NETWORK] });
  await gone.sync.request({ serviceLineId: SL, correlationId: CORR });
  w.restartWorker();
  w.clock.now += FAST;
  const next = page(w);
  assert.equal((await next.sync.resume())[0].state, 'synced');
  assert.deepEqual(next.calls.syncs, [{ serviceLineId: SL, correlationId: CORR }]);
});

// ---- a billing contact: synced after, once; the contact is never written again ------------

await check('a billing contact create or keep is synced after it, with its own correlation — and retried, never re-written', async () => {
  for (const operation of ['billing_contact_create', 'billing_contact_keep']) {
    const w = world();
    const pg = page(w, { answers: [EVENT_PENDING, NETWORK, answered('exact_match')] });
    const r = await pg.sync.request({ serviceLineId: SL, correlationId: CORR, operation });
    assert.equal(r.state, 'pending', operation);
    w.clock.now += FAST;
    await pg.sync.resume();
    w.clock.now += 30000;
    assert.equal((await pg.sync.resume())[0].state, 'synced', operation);
    assert.deepEqual(pg.calls.syncs, Array(3).fill({ serviceLineId: SL, correlationId: CORR }), operation);
    assert.deepEqual(w.entries(), {});
  }
});

await check('a billing contact while a reactivation\'s sync is still owed: one sync, under the REACTIVATION\'s correlation', async () => {
  const w = world();
  const pg = page(w, { answers: [NETWORK, answered()] });
  await pg.sync.request({ serviceLineId: SL, correlationId: CORR, operation: 'service_reactivate' });
  await pg.sync.request({ serviceLineId: SL, correlationId: CORR2, operation: 'billing_contact_create' });
  assert.deepEqual(pg.calls.syncs, [{ serviceLineId: SL, correlationId: CORR }, { serviceLineId: SL, correlationId: CORR }]);
  assert.deepEqual(w.entries(), {});
});

// ---- Starlink's own buttons ------------------------------------------------------------------

const observed = (message) => E.fromObserved({ source: 'slrc-observer', v: 1, httpStatus: 200, accepted: true, errorCodes: [], ...message });

await check('a pause made with Starlink\'s own button is followed by a sync of its line — and its stop, from its date', async () => {
  const o = observed({ kind: 'cancel_service', serviceLineId: SL, isImmediate: false, effectiveAt: EFFECTIVE });
  assert.equal(P.followTarget(o, OTHER_SL), SL, 'the page\'s line was preferred over the operation\'s');
  assert.deepEqual(P.effectFor(o), { kind: 'stopped', effectiveAt: EFFECTIVE });
  const w = world();
  const pg = page(w);
  const r = await pg.sync.request({ serviceLineId: P.followTarget(o, null), correlationId: CORR, operation: o.operation, effect: P.effectFor(o) });
  assert.equal(r.state, 'synced');
  assert.equal(r.effectPending, true);
  assert.deepEqual(pg.calls.syncs, [{ serviceLineId: SL, correlationId: CORR }]);
  assert.equal(w.entries()[SL].dueAt, EFFECT_DUE);
});

await check('a native pause Starlink answered with no effective time: synced now, and NO later sync is invented', async () => {
  const o = observed({ kind: 'cancel_service', serviceLineId: SL, isImmediate: false });
  assert.equal(P.effectFor(o), null);
  const w = world();
  const pg = page(w);
  const r = await pg.sync.request({ serviceLineId: SL, correlationId: CORR, operation: o.operation, effect: P.effectFor(o) });
  assert.equal(r.state, 'synced');
  assert.equal(r.effectPending, false, 'a future sync was promised with no date to base it on');
  assert.deepEqual(w.entries(), {});
});

await check('Starlink\'s own Resume is followed by a sync of its line, and ends a pending scheduled stop', async () => {
  const o = observed({ kind: 'subscription_resume', reference: REF, before: { serviceLineId: SL } });
  assert.equal(o.operation, 'service_pause_cancelled');
  assert.equal(P.followTarget(o, null), SL);
  const w = world();
  const pg = page(w, { line: () => lineDoc(true) });
  await pg.sync.request({ serviceLineId: SL, correlationId: CORR, operation: 'service_pause', effect: { kind: 'stopped', effectiveAt: EFFECTIVE } });
  await pg.sync.request({ serviceLineId: SL, correlationId: CORR2, operation: o.operation, effect: P.effectFor(o) });
  assert.deepEqual(w.entries(), {}, 'the cancelled stop is still waited for');
  w.clock.now = EFFECT_DUE;
  assert.deepEqual(await pg.sync.resume(), []);
});

// A plan change made with Starlink's own buttons used to be synced on the
// FIRST read — "now only", since Starlink gives no effective time for one —
// and a read Starlink had not caught up with still showed the old plan:
// LEVANT synced it and nobody synced again (2026-11-11 review, reproduced on
// 69e399cd). Now it waits for a read that shows its target, like the
// extension's own unconfirmed plan change; an unclassified update, whose
// meaning nobody knows, is still followed now only.
const ROAM_100 = 'cy-consumer-subscription-roam-100-0526';
const nativePlanChange = (schedule = 'false') => observed({ kind: 'product_update', reference: REF, productId: ROAM_100, schedule,
  targetIsStandby: false, before: { serviceLineId: SL, active: true, isStandby: false, productId: PID } });

await check('a plan change made on Starlink\'s page waits for its target; an unclassified update is followed now only', async () => {
  // A plan change only onto a product Starlink's change-options flagged normal (0.10.7).
  const plan = nativePlanChange();
  assert.equal(plan.operation, 'service_plan_change');
  assert.equal(P.followTarget(plan, null), SL);
  assert.deepEqual(P.effectFor(plan), { kind: 'plan_changed', proof: { subscriptionReferenceId: REF, productId: ROAM_100, timing: 'immediate' } });
  // For the next cycle — or a timing the page did not say — pending OR in place shows it.
  assert.equal(P.effectFor(nativePlanChange('true')).proof.timing, 'next_cycle');
  assert.equal(P.effectFor(nativePlanChange('maybe')).proof.timing, 'next_cycle');
  const scheduled = observed({ kind: 'product_update', reference: REF, productId: PID, schedule: 'true', before: null });
  assert.equal(scheduled.operation, 'subscription_update');
  assert.equal(P.followTarget(scheduled, SL), SL);
  assert.equal(P.effectFor(scheduled), null, 'an effect was invented for an update nobody classified');
  // Only a PAUSE's time schedules a stop, whatever another operation carries.
  assert.equal(P.effectFor({ ...plan, details: { effective_at: EFFECTIVE, is_immediate: true } }).kind, 'plan_changed');
  assert.equal(P.followTarget(scheduled, null), null, 'a line nobody can name was guessed');
  // A refused change, or one naming no subscription, has nothing to wait for.
  assert.equal(P.effectFor(observed({ kind: 'product_update', reference: REF, productId: ROAM_100, schedule: 'false', accepted: false, httpStatus: 400,
    targetIsStandby: false, before: { serviceLineId: SL, active: true, isStandby: false, productId: PID } })), null);
  assert.equal(P.effectFor({ ...plan, change: null }), null, 'a subscription was guessed');
});

await check('a plan change made on Starlink\'s page: no sync while the read still shows the OLD plan; one sync once it shows the new', async () => {
  const w = world();
  const o = nativePlanChange();
  let product = PID;
  const pg = page(w, { line: () => lineDoc(true, { productId: product }) });
  // As ops.js asks for it: the effect alone, never the line as it reads now.
  const first = await pg.sync.request({ serviceLineId: P.followTarget(o, null), correlationId: CORR, operation: o.operation, syncNow: false, effect: P.effectFor(o) });
  assert.deepEqual([first.state, first.reason], ['pending', 'awaiting_provider']);
  assert.equal(pg.calls.syncs.length, 0, 'synced on a read that still showed the old plan');
  w.clock.now += FAST;
  assert.equal((await pg.sync.resume())[0].reason, 'awaiting_provider');
  // Pending is not in place: an immediate change is shown only by its product.
  product = PID;
  const pendingDoc = () => lineDoc(true, { productId: PID, delayedProductId: ROAM_100 });
  assert.equal(P.effectApplied(P.effectFor(o), pendingDoc(), (proof, doc, kind) => PC.verifyLine(doc, proof.subscriptionReferenceId, proof.productId, proof.timing).verified), false);
  product = ROAM_100;
  w.clock.now += 30000;
  assert.equal((await pg.sync.resume())[0].state, 'synced');
  assert.deepEqual(pg.calls.syncs, [{ serviceLineId: SL, correlationId: CORR }], 'one sync, under the operation\'s correlation');
  assert.deepEqual(w.entries(), {});
});

await check('a plan change for the next cycle is shown once Starlink holds it pending; one never shown is said and never re-sent', async () => {
  const w = world();
  const o = nativePlanChange('true');
  let delayed = null;
  const pg = page(w, { line: () => lineDoc(true, { productId: PID, delayedProductId: delayed }) });
  await pg.sync.request({ serviceLineId: SL, correlationId: CORR, operation: o.operation, syncNow: false, effect: P.effectFor(o) });
  assert.equal(pg.calls.syncs.length, 0);
  delayed = ROAM_100;
  w.clock.now += FAST;
  assert.equal((await pg.sync.resume())[0].state, 'synced');

  const v = world();
  const never = page(v, { line: () => lineDoc(true, { productId: PID }) });
  await never.sync.request({ serviceLineId: SL, correlationId: CORR, operation: o.operation, syncNow: false, effect: P.effectFor(nativePlanChange()) });
  for (let i = 0; i < 40 && Object.keys(v.entries()).length; i++) {
    v.clock.now += 5 * 60 * 1000;
    await never.sync.resume();
  }
  assert.deepEqual(never.calls.dropped, ['unproven'], 'the employee was not told');
  assert.equal(never.calls.syncs.length, 0, 'the old plan was synced as the change');
  assert.deepEqual(v.entries(), {});
});

await check('a reactivation made on Starlink\'s page waits for the line to read active on its product — from Standby, in so many words', async () => {
  const ended = observed({ kind: 'product_update', reference: REF, productId: PID, schedule: 'false',
    before: { serviceLineId: SL, active: false, isStandby: false, productId: PID } });
  assert.equal(ended.operation, 'service_reactivate');
  assert.deepEqual(P.effectFor(ended), { kind: 'reactivated', proof: { subscriptionReferenceId: REF, productId: PID, fromStandby: false } });
  const standby = observed({ kind: 'product_update', reference: REF, productId: PID, schedule: 'false', targetIsStandby: false,
    before: { serviceLineId: SL, active: true, isStandby: true, productId: 'cy-consumer-standby-0526' } });
  assert.equal(standby.operation, 'service_reactivate');
  assert.equal(P.effectFor(standby).proof.fromStandby, true);

  const w = world();
  let active = false;
  const pg = page(w, { line: () => lineDoc(active) });
  await pg.sync.request({ serviceLineId: SL, correlationId: CORR, operation: ended.operation, syncNow: false, effect: P.effectFor(ended) });
  assert.equal(pg.calls.syncs.length, 0, 'synced while the line still read ended');
  active = true;
  w.clock.now += FAST;
  assert.equal((await pg.sync.resume())[0].state, 'synced');
  assert.deepEqual(pg.calls.syncs, [{ serviceLineId: SL, correlationId: CORR }]);
});

await check('a scheduled pause, then a plan change on Starlink\'s page: the change is synced when shown, and the stop still at its date', async () => {
  const w = world();
  let product = PID;
  let stopped = false;
  const pg = page(w, { line: () => lineDoc(!stopped, { productId: product }) });
  await pg.sync.request({ serviceLineId: SL, correlationId: CORR, operation: 'service_pause', effect: { kind: 'stopped', effectiveAt: EFFECTIVE } });
  assert.equal(pg.calls.syncs.length, 1);
  const o = nativePlanChange();
  await pg.sync.request({ serviceLineId: SL, correlationId: CORR2, operation: o.operation, syncNow: false, effect: P.effectFor(o) });
  assert.equal(pg.calls.syncs.length, 1, 'the old plan was synced');
  product = ROAM_100;
  w.clock.now += FAST;
  await pg.sync.resume();
  assert.deepEqual(pg.calls.syncs[1], { serviceLineId: SL, correlationId: CORR2 });
  assert.equal(w.entries()[SL].effect.kind, 'stopped', 'the scheduled stop was lost to the plan change');
  w.clock.now = EFFECT_DUE;
  stopped = true;
  await pg.sync.resume();
  assert.deepEqual(pg.calls.syncs[2], { serviceLineId: SL, correlationId: CORR }, 'the stop was not synced under the pause\'s correlation');
  assert.deepEqual(w.entries(), {});
});

await check('a refused, a cancelled, or a failed native operation causes no sync', async () => {
  const w = world();
  const pg = page(w);
  const refusedRun = await reactivate(w, pg, { sent: { reached: true, status: 400, json: { isValid: false, errors: [{ errorCode: 'NOPE' }] } } });
  assert.equal(refusedRun.outcome.state, 'refused');
  const cancelledRun = await reactivate(w, pg, { answer: () => null });
  assert.equal(cancelledRun.outcome.state, 'cancelled');
  assert.equal(pg.calls.syncs.length, 0);
  assert.deepEqual(w.entries(), {});
  const failedPause = observed({ kind: 'cancel_service', serviceLineId: SL, isImmediate: false, httpStatus: 403, accepted: false });
  assert.equal(P.followTarget(failedPause, SL), null);
  assert.equal(P.effectFor(failedPause), null);
});

// ---- a scheduled pause: now, and again when the stop lands --------------------------------

await check('scheduled pause: synced now; at its date a FRESH read is waited on; synced under the pause\'s correlation; no write', async () => {
  const w = world();
  let stopped = false;
  const pg = page(w, { line: () => lineDoc(!stopped), answers: [answered('exact_match'), NETWORK, answered('safe_provider_update')] });
  const effect = P.pauseEffect({ is_immediate: false, effective_at: EFFECTIVE }); // as ops.js builds it
  const now = await pg.sync.request({ serviceLineId: SL, correlationId: CORR, operation: 'service_pause', effect });
  assert.equal(now.state, 'synced');
  assert.equal(now.awaitingEffect, true);
  assert.equal(pg.calls.reads, 0, 'the now-sync waited on the stop');

  // Weeks pass with Starlink pages opening: nothing runs before the date.
  w.clock.now = Date.parse(EFFECTIVE) - 60 * 60 * 1000;
  assert.deepEqual(await pg.sync.resume(), []);
  assert.equal(pg.calls.scheduled.at(-1), EFFECT_DUE - w.clock.now);

  // Due, but Starlink still shows the line active: wait, on the slow table.
  w.clock.now = EFFECT_DUE;
  assert.equal((await pg.sync.resume())[0].reason, 'awaiting_provider');
  assert.equal(pg.calls.syncs.length, 1, 'synced before a read showed the stop');
  assert.equal(pg.calls.scheduled.at(-1), 15 * 60 * 1000);

  // The stop shows; LEVANT is away once, then answers.
  stopped = true;
  w.clock.now += 15 * 60 * 1000;
  assert.equal((await pg.sync.resume())[0].state, 'pending');
  w.clock.now += 30 * 60 * 1000;
  const done = await pg.sync.resume();
  assert.equal(done[0].state, 'synced');
  assert.equal(done[0].stage, 'effect');
  assert.deepEqual(pg.calls.syncs.slice(1), [{ serviceLineId: SL, correlationId: CORR }, { serviceLineId: SL, correlationId: CORR }]);
  assert.deepEqual(w.entries(), {}, 'kept after LEVANT answered');
  assert.equal(pg.calls.scheduled.at(-1), null);
});

await check('a stop shows as suspended or paused, not only inactive — the server\'s reading, Standby excluded', async () => {
  assert.equal(P.isStopped(lineDoc(true, { isPaused: true })), true);
  assert.equal(P.isStopped(lineDoc(true, { isSuspended: true })), true);
  assert.equal(P.isStopped(lineDoc(false)), true);
  assert.equal(P.isStopped(lineDoc(true)), false);
  assert.equal(P.isStopped(lineDoc(true, { isStandby: true })), false);
  assert.equal(P.isStopped(null), false);
  assert.equal(P.isStopped({ content: {} }), false);
});

await check('a scheduled stop Starlink never shows is dropped a week after its date — never synced, never re-sent', async () => {
  const w = world();
  const pg = page(w, { line: () => lineDoc(true) });
  await pg.sync.request({ serviceLineId: SL, correlationId: CORR, operation: 'service_pause', effect: { kind: 'stopped', effectiveAt: EFFECTIVE } });
  w.clock.now = EFFECT_DUE;
  for (let i = 0; i < 60 && Object.keys(w.entries()).length; i++) {
    await pg.sync.resume();
    w.clock.now += 4 * 60 * 60 * 1000;
  }
  assert.deepEqual(w.entries(), {});
  assert.equal(pg.calls.syncs.length, 1, 'the stop was synced without a read showing it');
  assert.ok(pg.calls.reads > 5);
});

await check('an immediate stop: synced now, then again once a read shows it — on the fast table', async () => {
  const w = world();
  let stopped = false;
  const pg = page(w, { line: () => lineDoc(!stopped) });
  const effect = P.effectFor(observed({ kind: 'cancel_service', serviceLineId: SL, isImmediate: true }));
  assert.deepEqual(effect, { kind: 'stopped', immediate: true });
  await pg.sync.request({ serviceLineId: SL, correlationId: CORR, operation: 'service_pause', effect });
  assert.equal((await pg.sync.resume())[0].reason, 'awaiting_provider');
  stopped = true;
  w.clock.now += FAST;
  assert.equal((await pg.sync.resume())[0].state, 'synced');
  assert.equal(pg.calls.syncs.length, 2);
});

await check('a manual sync settles today\'s sync, and the stop still gets its own at its date', async () => {
  const w = world();
  const pg = page(w, { line: () => lineDoc(false), answers: [NETWORK] });
  await pg.sync.request({ serviceLineId: SL, correlationId: CORR, operation: 'service_pause', effect: { kind: 'stopped', effectiveAt: EFFECTIVE } });
  assert.equal(await pg.sync.settle(SL), true);
  assert.equal(await pg.sync.settle(SL), false, 'settling again changed something');
  w.clock.now += FAST;
  assert.deepEqual(await pg.sync.resume(), [], 'the settled now-sync ran again');
  w.clock.now = EFFECT_DUE;
  assert.equal((await pg.sync.resume())[0].state, 'synced');
  assert.equal(pg.calls.syncs.length, 2);
});

await check('a manual sync with nothing but a now-sync waiting settles it outright', async () => {
  const w = world();
  const pg = page(w, { answers: [NETWORK] });
  await pg.sync.request({ serviceLineId: SL, correlationId: CORR });
  assert.equal(await pg.sync.settle(SL), true);
  assert.deepEqual(w.entries(), {});
  w.clock.now += FAST;
  assert.deepEqual(await pg.sync.resume(), []);
  assert.equal(pg.calls.syncs.length, 1);
});

await check('the timer is never armed past setTimeout\'s ceiling; a stop further out re-arms when it fires', async () => {
  const w = world();
  const pg = page(w);
  await pg.sync.request({ serviceLineId: SL, correlationId: CORR, operation: 'service_pause', effect: { kind: 'stopped', effectiveAt: '2026-11-25T00:00:00Z' } });
  assert.equal(pg.calls.scheduled.at(-1), P.MAX_TIMER_MS);
});

// ---- the write Starlink accepted but has not shown ----------------------------------------

await check('an unconfirmed reactivation waits for proof: no sync until a re-read shows it landed, then one sync', async () => {
  const w = world();
  let active = false;
  const pg = page(w, { line: () => lineDoc(active) });
  const { outcome, calls } = await reactivate(w, pg, { verified: false });
  assert.equal(outcome.state, 'unverified');
  assert.equal(outcome.followUp.queued, true, 'no follow-up was kept');
  assert.equal(calls.reports[0].result, 'verification_unknown');
  assert.equal(pg.calls.syncs.length, 0, 'synced before Starlink showed the write');

  w.clock.now += FAST;
  assert.equal((await pg.sync.resume())[0].reason, 'awaiting_provider');
  assert.equal(pg.calls.syncs.length, 0);

  active = true;
  w.clock.now += 30000;
  assert.equal((await pg.sync.resume())[0].state, 'synced');
  assert.deepEqual(pg.calls.syncs, [{ serviceLineId: SL, correlationId: CORR }]);
  assert.equal(calls.writes, 1, 'the unconfirmed write was re-sent');
});

await check('an unconfirmed plan change waits for the line to show the target product — not for "active" — then syncs once', async () => {
  const w = world();
  const ROAM_100 = 'cy-consumer-subscription-roam-100-0526';
  let product = ROAM_100;
  const pg = page(w, { line: () => lineDoc(true, { productId: product }) });
  const queued = await pg.sync.request({
    serviceLineId: SL, correlationId: CORR, operation: 'service_plan_change', syncNow: false,
    effect: { kind: 'plan_changed', proof: { subscriptionReferenceId: REF, productId: PID } },
  });
  assert.equal(queued.state, 'pending');
  assert.equal(queued.effectPending, true);
  // Active on the OLD plan proves nothing: a reactivation's proof would pass here.
  assert.equal(pg.calls.syncs.length, 0, 'synced while the line still showed the old plan');
  w.clock.now += FAST;
  assert.equal((await pg.sync.resume())[0].reason, 'awaiting_provider');
  assert.equal(pg.calls.syncs.length, 0);
  product = PID;
  w.clock.now += 30000;
  assert.equal((await pg.sync.resume())[0].state, 'synced');
  assert.deepEqual(pg.calls.syncs, [{ serviceLineId: SL, correlationId: CORR }]);
});

await check('a plan change Starlink never shows is dropped after its window: only reads, no sync, nothing re-sent', async () => {
  const w = world();
  const pg = page(w, { line: () => lineDoc(true, { productId: 'cy-consumer-subscription-roam-100-0526' }) });
  await pg.sync.request({
    serviceLineId: SL, correlationId: CORR, operation: 'service_plan_change', syncNow: false,
    effect: { kind: 'plan_changed', proof: { subscriptionReferenceId: REF, productId: PID } },
  });
  for (let i = 0; i < 40 && Object.keys(w.entries()).length; i++) {
    w.clock.now += 5 * 60 * 1000;
    await pg.sync.resume();
  }
  assert.deepEqual(w.entries(), {}, 'the proof was kept past its window');
  assert.deepEqual(pg.calls.dropped, ['unproven']);
  assert.equal(pg.calls.syncs.length, 0, 'an unproven change was synced');
  assert.ok(pg.calls.reads > 0, 'nothing was read');
});

await check('a lost answer too waits for proof — and one that never shows is dropped, never synced or re-sent', async () => {
  const w = world();
  const pg = page(w, { line: () => lineDoc(false) });
  const { outcome, calls } = await reactivate(w, pg, { verified: false, sent: { reached: false, status: null, json: null } });
  assert.equal(outcome.state, 'uncertain');
  for (let i = 0; i < 20 && Object.keys(w.entries()).length; i++) {
    w.clock.now += 15 * 60 * 1000;
    await pg.sync.resume();
  }
  assert.deepEqual(w.entries(), {});
  assert.deepEqual(pg.calls.dropped, ['unproven']);
  assert.equal(pg.calls.syncs.length, 0);
  assert.equal(calls.writes, 1);
});

await check('a stop read that fails is not a stop: it waits, and syncs nothing', async () => {
  const w = world();
  const pg = page(w, { line: new Error('503') });
  await pg.sync.request({ serviceLineId: SL, correlationId: CORR, operation: 'service_pause', syncNow: false, effect: { kind: 'stopped', immediate: true } });
  w.clock.now += FAST;
  assert.equal((await pg.sync.resume())[0].reason, 'awaiting_provider');
  assert.equal(pg.calls.syncs.length, 0);
  assert.ok(pg.calls.reads >= 2);
});

await check('a proof read that fails is not a proof: it waits', async () => {
  const w = world();
  const pg = page(w, { line: new Error('404') });
  const first = await pg.sync.request({ serviceLineId: SL, correlationId: CORR, operation: 'service_reactivate', syncNow: false,
    effect: { kind: 'reactivated', proof: { subscriptionReferenceId: REF, productId: PID, fromStandby: false } } });
  assert.equal(first.reason, 'awaiting_provider');
  assert.equal(pg.calls.syncs.length, 0);
});

// ---- the correlation ---------------------------------------------------------------------

await check('every retry carries the operation\'s correlation; a newer operation on the line replaces it', async () => {
  const w = world();
  const pg = page(w, { answers: [NETWORK, NETWORK, answered()] });
  await pg.sync.request({ serviceLineId: SL, correlationId: CORR });
  w.clock.now += FAST;
  await pg.sync.resume();
  assert.ok(pg.calls.syncs.every((s) => s.correlationId === CORR));

  await pg.sync.request({ serviceLineId: SL, correlationId: CORR2 });
  assert.equal(pg.calls.syncs.at(-1).correlationId, CORR2);
  assert.deepEqual(w.entries(), {});
});

// ---- what is final, what is bounded, what never happens ----------------------------------

await check('an answer is final — a finding included; a read that failed or a concurrent change is retried', async () => {
  assert.equal(P.classify(answered('safe_provider_update')), P.DONE);
  assert.equal(P.classify(answered('physical_device_mismatch', false)), P.DONE);
  assert.equal(P.classify(answered('provider_read_failed', false)), P.RETRY);
  assert.equal(P.classify(answered('concurrent_change', false)), P.RETRY);
  for (const error of ['operation_event_pending', 'network', 'bridge_unavailable', 'no_response', 'provider_sync_in_progress', 'reconnect_required', 'not_paired']) {
    assert.equal(P.classify(refused(error)), P.RETRY, error);
  }
  assert.equal(P.classify(refused('rate_limited', { status: 429 })), P.RETRY);
  assert.equal(P.classify(refused('internal_error', { retryable: true, status: 500 })), P.RETRY);
  assert.equal(P.classify(null), P.RETRY);
  assert.equal(P.classify(refused('provider_sync_disabled')), P.DROP);
  assert.equal(P.classify(refused('validation_error', { status: 422 })), P.DROP);
});

await check('a refusal that will not change is dropped, not retried', async () => {
  const w = world();
  const pg = page(w, { answers: [refused('provider_sync_disabled')] });
  assert.equal((await pg.sync.request({ serviceLineId: SL, correlationId: CORR })).state, 'dropped');
  assert.deepEqual(w.entries(), {});
  assert.deepEqual(pg.calls.dropped, ['refused']);
});

await check('one page load runs at most RUNS_PER_RESUME attempts; its timer brings the rest', async () => {
  const w = world();
  const pg = page(w, { answers: Array(30).fill(NETWORK) });
  for (let i = 0; i < 25; i++) await pg.sync.request({ serviceLineId: `SL-DF-${1000000 + i}-00001-01`, correlationId: CORR });
  w.clock.now += FAST;
  const later = page(w, { answers: Array(30).fill(NETWORK) });
  assert.equal((await later.sync.resume()).length, P.RUNS_PER_RESUME);
  assert.equal(later.calls.scheduled.at(-1), 1000, 'the rest was not armed for');
});

await check('a page load with nothing kept syncs nothing and arms no timer', async () => {
  const w = world();
  const pg = page(w);
  assert.deepEqual(await pg.sync.resume(), []);
  assert.equal(pg.calls.syncs.length, 0);
  assert.deepEqual(pg.calls.scheduled, [null]);
});

// ---- 0.21.0: a Priority line's blocks changed on Starlink's own editor -----------------------
//
// The observed «add to current cycle» (2026-11-10): Local Priority 50 GB -> 100 GB.
// Starlink's pool can trail its 200, and a read taken before the one-off shows
// looks exactly like a change for the next cycle — so the sync waits for a
// read that SHOWS the operation, and never re-sends it.

const POOL = 'DP-7f3a9c11-0b2e';
const B50 = 'cy-consumer-local-priority-50gb-data-block';
const B500 = 'cy-consumer-local-priority-500gb-data-block';
const CYCLE_START = '2026-09-05T00:00:00Z';
const CYCLE_END = '2026-10-05T00:00:00Z';
const block = (id, count, type, start = CYCLE_START, end = CYCLE_END) => ({
  topUpProductId: id, topUpCount: count, totalDataAmount: count * 50000000000, dataUnitType: 'Bytes', dataBlockType: type, startDate: start, expirationDate: end,
});
/** The line and its pool as a fresh read would bring them, at the world's clock. */
const priorityRead = (w, { reserved, blocks, reference = REF, pool = POOL }) => ({
  content: { accountReferenceId: 'ACC-X', subscription: { subscriptionReferenceId: reference, productId: 'cy-consumer-local-priority-0526', active: true, isStandby: false, dataPoolId: pool } },
  data_pool: { content: {
    dataPoolId: pool, productId: 'cy-consumer-local-priority-0526', dataProductType: 'Land', usageLimit: 100000000000,
    reservedDataBlocks: reserved.map(([id, n]) => ({ topUpProductId: id, reservedUnits: n, dataPerTopUp: 50000000000, dataUnitType: 'Bytes' })),
    dataBlocks: blocks,
  } },
  observed_at: new Date(w.clock.now).toISOString(),
});
const upgradeObserved = (extra = {}) => observed({
  kind: 'recurring_data', reference: REF, before: { serviceLineId: SL }, applyToCurrentMonth: true,
  blocks: [{ productId: B50, count: 2 }, { productId: B500, count: 0 }], ...extra,
});

await check('«add to current cycle»: no sync until a read shows the target AND the one-off it bought; then one sync, no write', async () => {
  const w = world();
  const o = upgradeObserved();
  const at = new Date(w.clock.now).toISOString();
  assert.equal(P.followTarget(o, OTHER_SL), SL);
  const effect = P.effectFor(o, at);
  assert.equal(effect.kind, 'data_blocks');
  let state = 'before';
  const pg = page(w, { line: () => priorityRead(w, {
    reserved: state === 'before' ? [[B50, 1]] : [[B50, 2], [B500, 0]],
    blocks: [block(B50, 1, 'RecurringPerBillingCycle'), ...(state === 'bought' ? [block(B50, 1, 'OneTimePurchase', at)] : [])],
  }) });

  const first = await pg.sync.request({ serviceLineId: SL, correlationId: CORR, operation: o.operation, syncNow: false, effect });
  assert.deepEqual([first.state, first.reason, first.effectPending], ['pending', 'awaiting_provider', true]);
  assert.equal(pg.calls.syncs.length, 0, 'synced a read Starlink had not caught up with');
  assert.deepEqual(pg.calls.readEffects, ['data_blocks'], 'the read was not asked for the pool');

  // Reserved, but the one-off not yet there: still a "next cycle" look — wait.
  state = 'reserved';
  w.clock.now += FAST;
  assert.equal((await pg.sync.resume())[0].reason, 'awaiting_provider');
  assert.equal(pg.calls.syncs.length, 0);

  state = 'bought';
  w.clock.now += 30000;
  const done = await pg.sync.resume();
  assert.equal(done[0].state, 'synced');
  assert.deepEqual(pg.calls.syncs, [{ serviceLineId: SL, correlationId: CORR }]);
  assert.deepEqual(w.entries(), {});
});

await check('real prorated 35 + 50 current allowance still verifies nominal 100 upgrade', async () => {
  const w = world();
  const o = upgradeObserved();
  const at = new Date(w.clock.now).toISOString();
  const pg = page(w, { line: () => {
    const read = priorityRead(w, { reserved: [[B50, 2], [B500, 0]], blocks: [
      { ...block(B50, 1, 'RecurringPerBillingCycle'), totalDataAmount: 34946236559, dataPerTopUp: 34946236559 },
      block(B50, 1, 'OneTimePurchase', at),
    ] });
    read.data_pool.content.usageLimit = 84946236559;
    return read;
  } });
  const done = await pg.sync.request({ serviceLineId: SL, correlationId: CORR, operation: o.operation, syncNow: false, effect: P.effectFor(o, at) });
  assert.equal(done.state, 'synced');
  assert.deepEqual(pg.calls.syncs, [{ serviceLineId: SL, correlationId: CORR }]);
});

await check('a monthly change is shown by its reservation alone — nothing one-off is waited for', async () => {
  const w = world();
  const o = observed({ kind: 'bulk_reserved', dataPoolId: POOL, serviceLineId: SL, applyToCurrentMonth: false,
    blocks: [{ productId: B50, count: 2 }, { productId: B500, count: 0 }] });
  assert.equal(o.result, 'verification_unknown');
  const pg = page(w, { line: () => priorityRead(w, { reserved: [[B50, 2], [B500, 0]], blocks: [block(B50, 1, 'RecurringPerBillingCycle')] }) });
  const r = await pg.sync.request({ serviceLineId: SL, correlationId: CORR, operation: o.operation, syncNow: false, effect: P.effectFor(o, new Date(w.clock.now).toISOString()) });
  assert.equal(r.state, 'synced');
  assert.equal(pg.calls.syncs.length, 1);
});

// A one-off bought BEFORE the operation is never its trace — but it is what
// the line already held. This used to wait two hours and say Starlink never
// showed the change; with the target already held there is nothing left for
// the operation to buy, so the read is final: it is synced, and LEVANT's
// chain proof holds the line (no recorded upgrade bought that one-off —
// ProviderSyncPlanBindingEndToEndTest). What it must NOT do is stand in for
// a purchase still owed: a target above it keeps waiting for its own.
await check('a one-off bought BEFORE the operation is what the line held, never its purchase: final when it holds the target, else its own is awaited', async () => {
  const w = world();
  const o = upgradeObserved();
  const at = new Date(w.clock.now).toISOString();
  const earlier = new Date(w.clock.now - 60 * 60 * 1000).toISOString();
  const pg = page(w, { line: () => priorityRead(w, {
    reserved: [[B50, 2], [B500, 0]], blocks: [block(B50, 1, 'RecurringPerBillingCycle'), block(B50, 1, 'OneTimePurchase', earlier)],
  }) });
  const r = await pg.sync.request({ serviceLineId: SL, correlationId: CORR, operation: o.operation, syncNow: false, effect: P.effectFor(o, at) });
  assert.equal(r.state, 'synced', 'a final read was left waiting two hours');

  const v = world();
  const to150 = upgradeObserved({ blocks: [{ productId: B50, count: 3 }] });
  const owed = page(v, { line: () => priorityRead(v, {
    reserved: [[B50, 3]], blocks: [block(B50, 1, 'RecurringPerBillingCycle'), block(B50, 1, 'OneTimePurchase', earlier)],
  }) });
  await owed.sync.request({ serviceLineId: SL, correlationId: CORR, operation: to150.operation, syncNow: false, effect: P.effectFor(to150, at) });
  for (let i = 0; i < 40 && Object.keys(v.entries()).length; i++) {
    v.clock.now += 5 * 60 * 1000;
    await owed.sync.resume();
  }
  assert.deepEqual(owed.calls.dropped, ['unproven']);
  assert.equal(owed.calls.syncs.length, 0, 'an earlier top-up was synced as the purchase still owed');
});

await check('a second upgrade in one cycle (100→150 after 50→100): synced once ITS OWN one-off shows, beside the first one\'s', async () => {
  const w = world();
  const o = upgradeObserved({ blocks: [{ productId: B50, count: 3 }, { productId: B500, count: 0 }] });
  const at = new Date(w.clock.now).toISOString();
  const first = block(B50, 1, 'OneTimePurchase', new Date(w.clock.now - 20 * 60 * 1000).toISOString());
  let own = false;
  const pg = page(w, { line: () => priorityRead(w, {
    reserved: [[B50, 3], [B500, 0]],
    blocks: [block(B50, 1, 'RecurringPerBillingCycle'), first, ...(own ? [block(B50, 1, 'OneTimePurchase', at)] : [])],
  }) });
  const r = await pg.sync.request({ serviceLineId: SL, correlationId: CORR, operation: o.operation, syncNow: false, effect: P.effectFor(o, at) });
  assert.deepEqual([r.state, r.reason], ['pending', 'awaiting_provider'], 'the first upgrade\'s one-off was taken for this one');
  own = true;
  w.clock.now += FAST;
  assert.equal((await pg.sync.resume())[0].state, 'synced', 'the second upgrade was held by the first one\'s one-off');
  assert.deepEqual(pg.calls.syncs, [{ serviceLineId: SL, correlationId: CORR }]);
});

await check('a switched tab or account proves nothing: another line, another pool, or a read that fails — it waits', async () => {
  // The «add to current cycle» names its subscription, the monthly path its pool.
  const byReference = observed({ kind: 'recurring_data', reference: REF, before: { serviceLineId: SL }, applyToCurrentMonth: false, blocks: [{ productId: B50, count: 2 }] });
  const byPool = observed({ kind: 'bulk_reserved', dataPoolId: POOL, serviceLineId: SL, applyToCurrentMonth: false, blocks: [{ productId: B50, count: 2 }] });
  const shown = (w, over) => priorityRead(w, { reserved: [[B50, 2]], blocks: [block(B50, 2, 'RecurringPerBillingCycle')], ...over });
  // Control: the same read on the right line and pool IS the change.
  assert.equal(DB.observedChangeShown(P.effectFor(byReference, new Date(START).toISOString()).proof, (() => { const d = shown(world(), {}); return { serviceLine: d, dataPool: d.data_pool, observedAt: d.observed_at }; })()), true);
  for (const [name, o, read] of [
    ['another subscription on the read', byReference, (w) => shown(w, { reference: '00000000-aaaa-4bbb-8ccc-000000000000' })],
    ['another pool', byPool, (w) => shown(w, { pool: 'DP-other-pool-1' })],
    ['a read that fails (the session is on another account)', byPool, () => new Error('403')],
  ]) {
    const w = world();
    const pg = page(w, { line: () => read(w) });
    const r = await pg.sync.request({ serviceLineId: SL, correlationId: CORR, operation: o.operation, syncNow: false, effect: P.effectFor(o, new Date(w.clock.now).toISOString()) });
    assert.deepEqual([r.state, r.reason], ['pending', 'awaiting_provider'], name);
    assert.equal(pg.calls.syncs.length, 0, name);
    assert.ok(w.entries()[SL], `${name}: the sync was given up at once`);
  }
});

await check('a refused data-block change is not followed; one whose target was unreadable has nothing to wait for', async () => {
  const refusedChange = upgradeObserved({ accepted: false, httpStatus: 400 });
  assert.equal(P.followTarget(refusedChange, SL), null);
  assert.equal(P.effectFor(refusedChange, new Date(START).toISOString()), null);
  const untargeted = upgradeObserved({ blocks: 'garbage' });
  assert.equal(P.followTarget(untargeted, null), SL, 'a change with an unreadable target was not followed at all');
  assert.equal(P.effectFor(untargeted, new Date(START).toISOString()), null, 'a target was invented');
  assert.equal(P.effectFor(upgradeObserved(), null), null, 'an effect with no operation time');
});

await check('a duplicated or a newer change keeps ONE wait for the newest target; a billing contact keeps it', async () => {
  const w = world();
  const pg = page(w, { line: () => priorityRead(w, { reserved: [[B50, 1]], blocks: [block(B50, 1, 'RecurringPerBillingCycle')] }) });
  const at = new Date(w.clock.now).toISOString();
  const effect = P.effectFor(upgradeObserved(), at);
  await pg.sync.request({ serviceLineId: SL, correlationId: CORR, operation: 'data_block_change', syncNow: false, effect });
  await pg.sync.request({ serviceLineId: SL, correlationId: CORR, operation: 'data_block_change', syncNow: false, effect });
  assert.equal(Object.keys(w.entries()).length, 1);
  // A billing contact on the same line: the wait survives.
  await pg.sync.request({ serviceLineId: SL, correlationId: CORR2, operation: 'billing_contact_create' });
  assert.equal(w.entries()[SL].effect.kind, 'data_blocks');
  // A newer change whose target nobody could read ends the old wait.
  await pg.sync.request({ serviceLineId: SL, correlationId: CORR2, operation: 'data_block_change' });
  assert.ok(!w.entries()[SL] || w.entries()[SL].effect === null, 'an older target was still awaited after a newer change');
});

await check('a line that is not a service line is never kept', async () => {
  const w = world();
  const pg = page(w);
  assert.equal((await pg.sync.request({ serviceLineId: '../../x', correlationId: CORR })).state, 'no_line');
  assert.equal((await pg.sync.request({ serviceLineId: null, correlationId: CORR })).state, 'no_line');
  assert.deepEqual(w.entries(), {});
});

if (failures.length > 0) {
  console.error(`\n${failures.length} post-operation-sync case(s) failed`);
  process.exit(1);
}

console.log(`\n${passed} cases passed`);
