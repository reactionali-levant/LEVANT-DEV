/*
 * The worker-owned automatic-sync queue — its races, executed.
 *
 * PR #29's first version kept this queue in each Starlink tab: read the map,
 * change it, write it back. Two tabs could lose each other's lines and both
 * "take" one lease. The queue now lives in the worker and serialises every
 * mutation. These cases run concurrent calls against a storage that SNAPSHOTS
 * on read and yields before answering — exactly the interleaving that loses
 * updates — so every race below fails if the serialisation is removed.
 *
 * Called by `UnifiedExtensionPackageTest`, which fails if this exits non-zero.
 *
 * argv: <path to the extension directory>
 */

import { strict as assert } from 'node:assert';
import { pathToFileURL } from 'node:url';
import path from 'node:path';

const dir = process.argv[2];
const Q = await import(pathToFileURL(path.join(dir, 'auto-sync-queue.js')).href);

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

const A = 'SL-DF-1000001-00001-01';
const B = 'SL-DF-2000002-00002-02';
const CORR1 = 'c0ffee00-0000-4000-8000-000000000001';
const CORR2 = 'c0ffee00-0000-4000-8000-000000000002';
const START = Date.parse('2026-09-28T20:00:00Z');
const tick = () => new Promise((r) => setImmediate(r));

/** A storage that reads a snapshot, then yields — the lost-update interleaving, every time. */
function world() {
  const memory = {};
  const clock = { now: START };
  let n = 0;
  const storage = {
    get: async (key) => { const value = structuredClone(memory[key]); await tick(); return { [key]: value }; },
    set: async (items) => { await tick(); for (const [k, v] of Object.entries(items)) memory[k] = structuredClone(v); },
  };
  // The pairing marker, read like storage (it yields): who this browser is paired as now.
  const w = { memory, clock, marker: 'pairing-A', entries: () => memory[Q.AUTO_SYNC_KEY] || {} };
  /** A (re)started worker: nothing in memory, the same storage. */
  w.restart = () => {
    w.queue = Q.createAutoSyncQueue({
      storage, now: () => clock.now, token: () => `t${++n}`,
      pairing: async () => { await tick(); return w.marker; },
    });
  };
  w.restart();
  return w;
}

// ---- the races the review named ------------------------------------------------------------

await check('A: two tabs enqueue DIFFERENT lines at once — both survive', async () => {
  const w = world();
  await Promise.all([
    w.queue.enqueue({ serviceLineId: A, correlationId: CORR1, operation: 'service_reactivate' }),
    w.queue.enqueue({ serviceLineId: B, correlationId: CORR2, operation: 'service_pause' }),
  ]);
  assert.deepEqual(Object.keys(w.entries()).sort(), [A, B]);
});

await check('B: two tabs enqueue the SAME line at once — exactly one entry, the later one', async () => {
  const w = world();
  const answers = await Promise.all([
    w.queue.enqueue({ serviceLineId: A, correlationId: CORR1 }),
    w.queue.enqueue({ serviceLineId: A, correlationId: CORR2 }),
  ]);
  assert.deepEqual(answers, [{ queued: true, effectPending: false }, { queued: true, effectPending: false }]);
  assert.deepEqual(Object.keys(w.entries()), [A]);
  assert.equal(w.entries()[A].correlationId, CORR2);
  assert.equal(w.entries()[A].attempts, 0);
});

await check('C: two tabs claim the same due line at once — only one gets it', async () => {
  const w = world();
  await w.queue.enqueue({ serviceLineId: A, correlationId: CORR1 });
  const claims = await Promise.all([w.queue.claim({ serviceLineId: A }), w.queue.claim({ serviceLineId: A }), w.queue.claim()]);
  assert.equal(claims.filter(Boolean).length, 1, `claimed ${claims.filter(Boolean).length} times`);
});

await check('D: one tab settles A while another enqueues B — B is never lost', async () => {
  const w = world();
  await w.queue.enqueue({ serviceLineId: A, correlationId: CORR1 });
  await Promise.all([
    w.queue.settle({ serviceLineId: A }),
    w.queue.enqueue({ serviceLineId: B, correlationId: CORR2 }),
  ]);
  assert.deepEqual(Object.keys(w.entries()), [B]);
});

await check('E: a resume (claim + report) while a new operation is enqueued — the new one survives', async () => {
  const w = world();
  await w.queue.enqueue({ serviceLineId: A, correlationId: CORR1 });
  const claimed = await w.queue.claim({ serviceLineId: A });
  await Promise.all([
    w.queue.report({ ...claimed, verdict: 'done' }),
    w.queue.enqueue({ serviceLineId: B, correlationId: CORR2 }),
  ]);
  assert.deepEqual(Object.keys(w.entries()), [B]);
});

await check('F: an older attempt finishing cannot delete a newer operation on the same line', async () => {
  const w = world();
  await w.queue.enqueue({ serviceLineId: A, correlationId: CORR1 });
  const old = await w.queue.claim({ serviceLineId: A });
  await w.queue.enqueue({ serviceLineId: A, correlationId: CORR2 });
  // Even while the older attempt is still in flight, the newer operation is its own, claimable at once.
  const newer = await w.queue.claim({ serviceLineId: A });
  assert.ok(newer, 'the newer operation was held behind the older attempt');
  assert.equal(newer.correlationId, CORR2);
  assert.deepEqual(await w.queue.report({ ...old, verdict: 'done' }), { outcome: 'stale' });
  assert.deepEqual(await w.queue.report({ ...old, verdict: 'drop' }), { outcome: 'stale' });
  assert.equal(w.entries()[A].correlationId, CORR2, 'the newer operation was deleted');
  assert.deepEqual(await w.queue.report({ ...newer, verdict: 'done' }), { outcome: 'removed' });
});

await check('F (concurrent): an older attempt reports while a newer operation is enqueued — the newer one stays', async () => {
  const w = world();
  await w.queue.enqueue({ serviceLineId: A, correlationId: CORR1 });
  const old = await w.queue.claim({ serviceLineId: A });
  await Promise.all([
    w.queue.enqueue({ serviceLineId: A, correlationId: CORR2 }),
    w.queue.report({ ...old, verdict: 'done' }),
  ]);
  assert.equal(w.entries()[A]?.correlationId, CORR2);
});

await check('a manual sync during an attempt: that attempt cannot then consume the future effect', async () => {
  const w = world();
  await w.queue.enqueue({ serviceLineId: A, correlationId: CORR1, operation: 'service_pause', effect: { kind: 'stopped', effectiveAt: '2026-10-26T00:00:00Z' } });
  const attempt = await w.queue.claim({ serviceLineId: A });
  await w.queue.settle({ serviceLineId: A });
  assert.deepEqual(await w.queue.report({ ...attempt, verdict: 'done' }), { outcome: 'stale' });
  assert.equal(w.entries()[A].effect.kind, 'stopped');
});

await check('a report whose lease was taken over after it lapsed is stale too', async () => {
  const w = world();
  await w.queue.enqueue({ serviceLineId: A, correlationId: CORR1 });
  const slow = await w.queue.claim({ serviceLineId: A });
  w.clock.now += Q.LEASE_MS + 1;
  const takeover = await w.queue.claim({ serviceLineId: A });
  assert.ok(takeover, 'a lapsed lease was not taken over');
  assert.deepEqual(await w.queue.report({ ...slow, verdict: 'done' }), { outcome: 'stale' });
  assert.deepEqual(await w.queue.report({ ...takeover, verdict: 'done' }), { outcome: 'removed' });
});

await check('fifty tabs enqueueing fifty lines at once lose none', async () => {
  const w = world();
  const lines = Array.from({ length: 50 }, (_, i) => `SL-DF-${3000000 + i}-00003-03`);
  await Promise.all(lines.map((l) => w.queue.enqueue({ serviceLineId: l, correlationId: CORR1 })));
  assert.equal(Object.keys(w.entries()).length, 50);
});

// ---- retries ---------------------------------------------------------------------------------

await check('a retry is rescheduled with backoff and cannot be claimed before it is due', async () => {
  const w = world();
  await w.queue.enqueue({ serviceLineId: A, correlationId: CORR1 });
  const c = await w.queue.claim({ serviceLineId: A });
  const r = await w.queue.report({ ...c, verdict: 'retry' });
  assert.equal(r.outcome, 'rescheduled');
  assert.equal(r.dueAt, START + 15000);
  assert.equal(await w.queue.claim(), null);
  w.clock.now = r.dueAt;
  assert.ok(await w.queue.claim());
});

await check('a now-only entry expires after its day; a refusal that will not change is dropped', async () => {
  const w = world();
  await w.queue.enqueue({ serviceLineId: A, correlationId: CORR1 });
  w.clock.now += Q.NOW_MAX_AGE_MS + 1;
  assert.equal(await w.queue.claim(), null);
  assert.deepEqual(w.entries(), {});
  await w.queue.enqueue({ serviceLineId: B, correlationId: CORR2 });
  const c = await w.queue.claim({ serviceLineId: B });
  assert.deepEqual(await w.queue.report({ ...c, verdict: 'drop' }), { outcome: 'dropped' });
  assert.deepEqual(w.entries(), {});
});

// ---- a scheduled pause: now, then at its effective time --------------------------------------

const EFFECTIVE = '2026-10-26T00:00:00Z';

await check('a scheduled pause: a sync now, then a sync from its effective time — both from ONE entry', async () => {
  const w = world();
  await w.queue.enqueue({ serviceLineId: A, correlationId: CORR1, operation: 'service_pause', effect: { kind: 'stopped', effectiveAt: EFFECTIVE } });
  const now = await w.queue.claim({ serviceLineId: A });
  assert.equal(now.stage, 'now');
  assert.deepEqual(await w.queue.report({ ...now, verdict: 'done' }), { outcome: 'awaiting_effect' });
  assert.equal(await w.queue.claim(), null, 'the effect was claimable before its time');
  assert.equal(w.entries()[A].dueAt, Date.parse(EFFECTIVE) + Q.EFFECT_MARGIN_MS);

  w.clock.now = Date.parse(EFFECTIVE) + Q.EFFECT_MARGIN_MS;
  const effect = await w.queue.claim();
  assert.equal(effect.stage, 'effect');
  assert.equal(effect.effect.kind, 'stopped');
  assert.equal(effect.correlationId, CORR1);
  // Starlink has not applied it yet: the effect waits, with an effect's backoff.
  const later = await w.queue.report({ ...effect, verdict: 'retry' });
  assert.equal(later.dueAt, w.clock.now + 15 * 60 * 1000);
  w.clock.now = later.dueAt;
  const again = await w.queue.claim();
  assert.deepEqual(await w.queue.report({ ...again, verdict: 'done' }), { outcome: 'removed' });
  assert.deepEqual(w.entries(), {});
});

await check('an effect Starlink never shows is dropped a week after its time', async () => {
  const w = world();
  await w.queue.enqueue({ serviceLineId: A, correlationId: CORR1, operation: 'service_pause', syncNow: false, effect: { kind: 'stopped', effectiveAt: EFFECTIVE } });
  w.clock.now = Date.parse(EFFECTIVE) + Q.EFFECT_MARGIN_MS + Q.EFFECT_WINDOW_MS + 1;
  assert.equal(await w.queue.claim(), null);
  assert.deepEqual(w.entries(), {});
});

await check('no effective time — or one past any billing cycle — schedules nothing rather than a guess', async () => {
  const w = world();
  assert.deepEqual(await w.queue.enqueue({ serviceLineId: A, syncNow: false, effect: { kind: 'stopped' } }), { error: 'nothing_to_sync' });
  assert.deepEqual(await w.queue.enqueue({ serviceLineId: A, syncNow: false, effect: { kind: 'stopped', effectiveAt: 'next month' } }), { error: 'nothing_to_sync' });
  assert.deepEqual(await w.queue.enqueue({ serviceLineId: A, syncNow: false, effect: { kind: 'stopped', effectiveAt: '2027-06-01T00:00:00Z' } }), { error: 'nothing_to_sync' });
  // With a `now` sync, the operation still gets that — just no future one, and it is told so.
  assert.deepEqual(await w.queue.enqueue({ serviceLineId: A, correlationId: CORR1, operation: 'service_pause', effect: { kind: 'stopped' } }), { queued: true, effectPending: false });
  assert.equal(w.entries()[A].effect, null);
  assert.deepEqual(await w.queue.enqueue({ serviceLineId: A, correlationId: CORR1, operation: 'service_pause', effect: { kind: 'stopped', effectiveAt: EFFECTIVE } }), { queued: true, effectPending: true });
});

await check('a manual sync settles the sync of today, never the future effect', async () => {
  const w = world();
  await w.queue.enqueue({ serviceLineId: A, correlationId: CORR1, operation: 'service_pause', effect: { kind: 'stopped', effectiveAt: EFFECTIVE } });
  assert.deepEqual(await w.queue.settle({ serviceLineId: A }), { settled: true });
  assert.equal(w.entries()[A].syncNow, false);
  assert.equal(w.entries()[A].dueAt, Date.parse(EFFECTIVE) + Q.EFFECT_MARGIN_MS);
});

await check('a Resume or a reactivation cancels a pending stop; a plan change keeps it', async () => {
  for (const [operation, kept] of [['service_pause_cancelled', false], ['service_reactivate', false], ['service_plan_change', true], ['subscription_update', true]]) {
    const w = world();
    await w.queue.enqueue({ serviceLineId: A, correlationId: CORR1, operation: 'service_pause', effect: { kind: 'stopped', effectiveAt: EFFECTIVE } });
    await w.queue.enqueue({ serviceLineId: A, correlationId: CORR2, operation });
    assert.equal(w.entries()[A].effect !== null, kept, operation);
    if (kept) assert.equal(w.entries()[A].effect.correlationId, CORR1, 'the kept effect lost its own correlation');
  }
});

await check('a kept effect syncs under the PAUSE\'s correlation, the newer operation\'s sync under its own', async () => {
  const w = world();
  await w.queue.enqueue({ serviceLineId: A, correlationId: CORR1, operation: 'service_pause', effect: { kind: 'stopped', effectiveAt: EFFECTIVE } });
  await w.queue.enqueue({ serviceLineId: A, correlationId: CORR2, operation: 'service_plan_change' });
  const now = await w.queue.claim();
  assert.equal(now.correlationId, CORR2);
  await w.queue.report({ ...now, verdict: 'done' });
  w.clock.now = Date.parse(EFFECTIVE) + Q.EFFECT_MARGIN_MS;
  const effect = await w.queue.claim();
  assert.equal(effect.stage, 'effect');
  assert.equal(effect.correlationId, CORR1);
});

await check('an unconfirmed reactivation waits for proof for two hours, with no sync of its own now', async () => {
  const w = world();
  const proof = { subscriptionReferenceId: '6b2e4f7a-7bd3-417c-a294-c425d1c9860d', productId: 'cy-consumer-subscription-roam-100-0526', fromStandby: false };
  await w.queue.enqueue({ serviceLineId: A, correlationId: CORR1, operation: 'service_reactivate', syncNow: false, effect: { kind: 'reactivated', proof } });
  const c = await w.queue.claim();
  assert.equal(c.stage, 'effect');
  assert.deepEqual(c.effect.proof, proof);
  // A proof lands within minutes: it is re-read on the fast table, not the calendar one.
  assert.equal((await w.queue.report({ ...c, verdict: 'retry' })).dueAt, w.clock.now + 15000);
  w.clock.now += Q.PROOF_WINDOW_MS + 1;
  assert.equal(await w.queue.claim(), null);
  assert.deepEqual(w.entries(), {});
});

await check('an unconfirmed plan change waits for proof the same way; a newer plan update ends it, a pause does not', async () => {
  const w = world();
  const proof = { subscriptionReferenceId: '6b2e4f7a-7bd3-417c-a294-c425d1c9860d', productId: 'cy-consumer-subscription-mini-mobile-regional-increased-0526' };
  await w.queue.enqueue({ serviceLineId: A, correlationId: CORR1, operation: 'service_plan_change', syncNow: false, effect: { kind: 'plan_changed', proof } });
  const c = await w.queue.claim();
  assert.equal(c.stage, 'effect');
  assert.equal(c.effect.kind, 'plan_changed');
  // Rebuilt with its timing: none given is the strict, immediate one.
  assert.deepEqual(c.effect.proof, { ...proof, timing: 'immediate' });
  // A pause later keeps the proof owed; a newer plan update's own read covers it.
  await w.queue.enqueue({ serviceLineId: A, correlationId: CORR2, operation: 'service_pause' });
  assert.equal(w.entries()[A].effect.kind, 'plan_changed');
  await w.queue.enqueue({ serviceLineId: A, correlationId: CORR2, operation: 'service_plan_change' });
  assert.equal(w.entries()[A].effect, null);
  // A proof that names nothing schedules nothing.
  assert.deepEqual(await w.queue.enqueue({ serviceLineId: A, syncNow: false, effect: { kind: 'plan_changed', proof: { productId: '../x' } } }), { error: 'nothing_to_sync' });
});

await check('a plan change made on Starlink\'s page keeps its timing: next cycle, or the strict one for anything else', async () => {
  const w = world();
  const proof = { subscriptionReferenceId: '6b2e4f7a-7bd3-417c-a294-c425d1c9860d', productId: 'cy-consumer-subscription-roam-100-0526' };
  for (const [timing, kept] of [['next_cycle', 'next_cycle'], ['immediate', 'immediate'], ['whenever', 'immediate'], [undefined, 'immediate']]) {
    await w.queue.enqueue({ serviceLineId: A, correlationId: CORR1, operation: 'service_plan_change', syncNow: false, effect: { kind: 'plan_changed', proof: { ...proof, timing } } });
    assert.equal(w.entries()[A].effect.proof.timing, kept, String(timing));
  }
});

await check('a scheduled stop waits BEHIND a newer effect it is not ended by — and comes back, whether that effect is synced or given up', async () => {
  const planProof = { subscriptionReferenceId: '6b2e4f7a-7bd3-417c-a294-c425d1c9860d', productId: 'cy-consumer-subscription-roam-100-0526', timing: 'immediate' };
  const STOP_DUE = Date.parse(EFFECTIVE) + Q.EFFECT_MARGIN_MS;
  for (const ending of ['synced', 'given up']) {
    const w = world();
    await w.queue.enqueue({ serviceLineId: A, correlationId: CORR1, operation: 'service_pause', syncNow: false, effect: { kind: 'stopped', effectiveAt: EFFECTIVE } });
    // A plan change made on Starlink's page: its own wait goes first.
    await w.queue.enqueue({ serviceLineId: A, correlationId: CORR2, operation: 'service_plan_change', syncNow: false, effect: { kind: 'plan_changed', proof: planProof } });
    assert.equal(w.entries()[A].effect.kind, 'plan_changed', ending);
    assert.equal(w.entries()[A].later.kind, 'stopped', `${ending}: the scheduled stop was lost`);
    const c = await w.queue.claim();
    assert.equal(c.effect.kind, 'plan_changed');
    if (ending === 'synced') {
      assert.equal((await w.queue.report({ serviceLineId: A, token: c.token, verdict: 'done' })).outcome, 'removed');
    } else {
      // The last attempt inside its two hours: its retry would land past them.
      w.clock.now += Q.PROOF_WINDOW_MS - 1000;
      const last = await w.queue.claim();
      assert.equal(last.effect.kind, 'plan_changed');
      // Given up is said as such, though the stop takes its place.
      assert.equal((await w.queue.report({ serviceLineId: A, token: last.token, verdict: 'retry' })).outcome, 'expired');
    }
    const e = w.entries()[A];
    assert.deepEqual([e.effect.kind, e.effect.correlationId, e.later, e.dueAt], ['stopped', CORR1, null, STOP_DUE], ending);
    // At its date, the stop is claimed under the pause's own correlation.
    w.clock.now = STOP_DUE;
    const stop = await w.queue.claim();
    assert.deepEqual([stop.stage, stop.effect.kind, stop.correlationId], ['effect', 'stopped', CORR1], ending);
  }
  // A reactivation ends a scheduled stop: nothing waits behind its proof.
  const w = world();
  await w.queue.enqueue({ serviceLineId: A, correlationId: CORR1, operation: 'service_pause', syncNow: false, effect: { kind: 'stopped', effectiveAt: EFFECTIVE } });
  await w.queue.enqueue({ serviceLineId: A, correlationId: CORR2, operation: 'service_reactivate', syncNow: false,
    effect: { kind: 'reactivated', proof: { subscriptionReferenceId: planProof.subscriptionReferenceId, productId: planProof.productId } } });
  assert.equal(w.entries()[A].later, null, 'a stop the reactivation ended was kept behind it');
  // A proof wait is not kept behind another: the newer one's own read covers it.
  await w.queue.enqueue({ serviceLineId: B, correlationId: CORR1, operation: 'service_plan_change', syncNow: false, effect: { kind: 'plan_changed', proof: planProof } });
  await w.queue.enqueue({ serviceLineId: B, correlationId: CORR2, operation: 'data_block_change', syncNow: false, effect: { kind: 'data_blocks',
    proof: { subscriptionReferenceId: null, dataPoolId: null, currentCycle: false, sentAt: '2026-09-28T20:00:00.000Z', blocks: [{ productId: 'cy-consumer-local-priority-50gb-data-block', count: 2 }] } } });
  assert.deepEqual([w.entries()[B].effect.kind, w.entries()[B].later], ['data_blocks', null]);
  // A newer operation with no effect of its own keeps both, in order.
  const v = world();
  await v.queue.enqueue({ serviceLineId: A, correlationId: CORR1, operation: 'service_pause', syncNow: false, effect: { kind: 'stopped', effectiveAt: EFFECTIVE } });
  await v.queue.enqueue({ serviceLineId: A, correlationId: CORR2, operation: 'service_plan_change', syncNow: false, effect: { kind: 'plan_changed', proof: planProof } });
  await v.queue.enqueue({ serviceLineId: A, correlationId: CORR2, operation: 'billing_contact_create' });
  assert.deepEqual([v.entries()[A].effect.kind, v.entries()[A].later.kind], ['plan_changed', 'stopped']);
  // A newer pause replaces the stop that waited, not the wait in front.
  await v.queue.enqueue({ serviceLineId: A, correlationId: CORR2, operation: 'service_pause', syncNow: false, effect: { kind: 'stopped', effectiveAt: '2026-10-27T00:00:00Z' } });
  assert.deepEqual([v.entries()[A].effect.kind, v.entries()[A].later.kind, v.entries()[A].later.effectiveAt], ['plan_changed', 'stopped', '2026-10-27T00:00:00Z']);
  // With no wait in front, a newer pause simply replaces the older stop.
  const u = world();
  await u.queue.enqueue({ serviceLineId: A, correlationId: CORR1, operation: 'service_pause', syncNow: false, effect: { kind: 'stopped', effectiveAt: EFFECTIVE } });
  await u.queue.enqueue({ serviceLineId: A, correlationId: CORR2, operation: 'service_pause', syncNow: false, effect: { kind: 'stopped', effectiveAt: '2026-10-27T00:00:00Z' } });
  assert.deepEqual([u.entries()[A].effect.effectiveAt, u.entries()[A].later], ['2026-10-27T00:00:00Z', null]);
});

await check('0.21.0: a data-block change waits for its read, rebuilt from its own keys; a malformed proof schedules nothing', async () => {
  const w = world();
  const proof = {
    subscriptionReferenceId: '6b2e4f7a-7bd3-417c-a294-c425d1c9860d', dataPoolId: null, currentCycle: true, sentAt: '2026-09-28T20:00:00.000Z',
    blocks: [{ productId: 'cy-consumer-local-priority-50gb-data-block', count: 2, cookie: 'x' }, { productId: 'cy-consumer-local-priority-500gb-data-block', count: 0 }],
    token: 'secret',
  };
  await w.queue.enqueue({ serviceLineId: A, correlationId: CORR1, operation: 'data_block_change', syncNow: false, effect: { kind: 'data_blocks', proof } });
  const c = await w.queue.claim();
  assert.equal(c.stage, 'effect');
  assert.deepEqual(c.effect.proof, {
    subscriptionReferenceId: proof.subscriptionReferenceId, dataPoolId: null, currentCycle: true, sentAt: proof.sentAt,
    blocks: [{ productId: 'cy-consumer-local-priority-50gb-data-block', count: 2 }, { productId: 'cy-consumer-local-priority-500gb-data-block', count: 0 }],
  });
  assert.equal(c.effect.until - c.effect.notBefore, Q.PROOF_WINDOW_MS);
  // A pause keeps the wait; a newer block change or plan switch ends it.
  await w.queue.enqueue({ serviceLineId: A, correlationId: CORR2, operation: 'service_pause' });
  assert.equal(w.entries()[A].effect.kind, 'data_blocks');
  await w.queue.enqueue({ serviceLineId: A, correlationId: CORR2, operation: 'data_block_change' });
  assert.equal(w.entries()[A].effect, null);
  for (const bad of [
    { ...proof, blocks: [] },
    { ...proof, blocks: [{ productId: '../x', count: 1 }] },
    { ...proof, blocks: [{ productId: 'cy-consumer-local-priority-50gb-data-block', count: 41 }] },
    { ...proof, blocks: Array.from({ length: 9 }, () => ({ productId: 'cy-a', count: 1 })) },
    { ...proof, sentAt: 'yesterday' },
    { ...proof, sentAt: undefined },
  ]) {
    assert.deepEqual(await w.queue.enqueue({ serviceLineId: B, syncNow: false, effect: { kind: 'data_blocks', proof: bad } }), { error: 'nothing_to_sync' }, JSON.stringify(bad));
  }
});

await check('an unproven plan change is waited for two hours at most, then dropped — never kept, never re-sent', async () => {
  const w = world();
  const proof = { subscriptionReferenceId: '6b2e4f7a-7bd3-417c-a294-c425d1c9860d', productId: 'cy-consumer-subscription-mini-mobile-regional-increased-0526' };
  await w.queue.enqueue({ serviceLineId: A, correlationId: CORR1, operation: 'service_plan_change', syncNow: false, effect: { kind: 'plan_changed', proof } });
  const c = await w.queue.claim();
  assert.equal(c.effect.until - c.effect.notBefore, Q.PROOF_WINDOW_MS);
  assert.equal((await w.queue.report({ ...c, verdict: 'retry' })).dueAt, w.clock.now + 15000, 'a proof is not re-read on the fast table');
  w.clock.now += Q.PROOF_WINDOW_MS + 1;
  assert.equal(await w.queue.claim(), null);
  assert.deepEqual(w.entries(), {});
});

await check('bounded: at most MAX_LINES lines, the oldest go first; a bad line is refused', async () => {
  const w = world();
  for (let i = 0; i < Q.MAX_LINES + 3; i++) {
    w.clock.now += 1;
    await w.queue.enqueue({ serviceLineId: `SL-DF-${4000000 + i}-00004-04`, correlationId: CORR1 });
  }
  assert.equal(Object.keys(w.entries()).length, Q.MAX_LINES);
  assert.ok(!('SL-DF-4000000-00004-04' in w.entries()));
  assert.deepEqual(await w.queue.enqueue({ serviceLineId: '../x' }), { error: 'invalid_line' });
});

await check('an immediate stop is re-read on the fast table too', async () => {
  const w = world();
  await w.queue.enqueue({ serviceLineId: A, correlationId: CORR1, operation: 'service_pause', syncNow: false, effect: { kind: 'stopped', immediate: true } });
  const c = await w.queue.claim();
  assert.equal(c.stage, 'effect');
  assert.equal((await w.queue.report({ ...c, verdict: 'retry' })).dueAt, w.clock.now + 15000);
});

await check('nextDueOf reads the stored queue for a tab\'s one timer, waiting out a live lease', async () => {
  assert.equal(Q.nextDueOf({}, 'p'), null);
  assert.equal(Q.nextDueOf(null, 'p'), null);
  assert.equal(Q.nextDueOf({ a: { pairing: 'p', dueAt: 5 }, b: { pairing: 'p', dueAt: 3 } }, 'p'), 3);
  assert.equal(Q.nextDueOf({ a: { pairing: 'p', dueAt: 5, lease: { token: 't', until: 90 } }, b: { pairing: 'p', dueAt: 30 } }, 'p'), 30);
  // Another pairing's entry is never what a tab waits for.
  assert.equal(Q.nextDueOf({ a: { pairing: 'old', dueAt: 1 }, b: { pairing: 'p', dueAt: 30 } }, 'p'), 30);
  const w = world();
  await w.queue.enqueue({ serviceLineId: A, correlationId: CORR1 });
  await w.queue.claim();
  assert.equal(await w.queue.nextDue(), START + Q.LEASE_MS);
});

// ---- pairing: a kept sync belongs to the person whose operation it follows ----------------

const PAUSE = { operation: 'service_pause', effect: { kind: 'stopped', effectiveAt: EFFECTIVE } };
const EFFECT_DUE = Date.parse(EFFECTIVE) + Q.EFFECT_MARGIN_MS;

await check('pairing A: a pending sync of the last pairing is never handed to the next one — it is dropped', async () => {
  const w = world();
  await w.queue.enqueue({ serviceLineId: A, correlationId: CORR1, operation: 'service_reactivate' });
  assert.equal(w.entries()[A].pairing, 'pairing-A');
  w.marker = 'pairing-B';
  assert.equal(await w.queue.nextDue(), null, 'the next person was armed for the last person\'s sync');
  assert.equal(await w.queue.claim({ serviceLineId: A }), null);
  assert.equal(await w.queue.claim(), null);
  assert.deepEqual(w.entries(), {});
});

await check('pairing B: a scheduled stop does not pass to the next pairing — before or at its date', async () => {
  const w = world();
  await w.queue.enqueue({ serviceLineId: A, correlationId: CORR1, ...PAUSE });
  const now = await w.queue.claim();
  assert.equal((await w.queue.report({ ...now, verdict: 'done' })).outcome, 'awaiting_effect');
  w.marker = 'pairing-B';
  // Employee B works the same line before the date: nothing of A's stop comes along.
  await w.queue.enqueue({ serviceLineId: A, correlationId: CORR2, operation: 'service_plan_change' });
  assert.equal(w.entries()[A].effect, null, 'the last pairing\'s scheduled stop was carried over');
  assert.equal(w.entries()[A].pairing, 'pairing-B');
  const planSync = await w.queue.claim();
  await w.queue.report({ ...planSync, verdict: 'done' });
  w.clock.now = EFFECT_DUE;
  assert.equal(await w.queue.claim(), null);
  assert.deepEqual(w.entries(), {});
});

await check('pairing B: an untouched scheduled stop is dropped at the date, never claimed by the new pairing', async () => {
  const w = world();
  await w.queue.enqueue({ serviceLineId: A, correlationId: CORR1, syncNow: false, ...PAUSE });
  w.marker = 'pairing-B';
  w.clock.now = EFFECT_DUE;
  assert.equal(await w.queue.nextDue(), null);
  assert.equal(await w.queue.claim(), null);
  assert.deepEqual(w.entries(), {});
});

await check('pairing C: the pairing changes during an attempt — its report is stale and its sync is refused', async () => {
  const w = world();
  await w.queue.enqueue({ serviceLineId: A, correlationId: CORR1 });
  await w.queue.enqueue({ serviceLineId: B, correlationId: CORR2 });
  const attempt = await w.queue.claim({ serviceLineId: A });
  assert.deepEqual(await w.queue.holds(attempt), { pairing: 'pairing-A' });
  w.marker = 'pairing-B';
  assert.equal(await w.queue.holds(attempt), null, 'the sync could still be sent under the new pairing');
  assert.deepEqual(await w.queue.report({ ...attempt, verdict: 'done' }), { outcome: 'stale' });
  assert.deepEqual(w.entries(), {}, 'the last pairing\'s entries outlived the change');
});

await check('pairing D: after re-pairing, the new person\'s entry on the SAME line cannot be touched by the old attempt', async () => {
  const w = world();
  await w.queue.enqueue({ serviceLineId: A, correlationId: CORR1, operation: 'service_reactivate' });
  const old = await w.queue.claim({ serviceLineId: A });
  w.marker = 'pairing-B';
  await Promise.all([
    w.queue.enqueue({ serviceLineId: A, correlationId: CORR2, operation: 'service_pause' }),
    w.queue.report({ ...old, verdict: 'done' }),
  ]);
  for (const verdict of ['done', 'drop', 'retry']) {
    assert.deepEqual(await w.queue.report({ ...old, verdict }), { outcome: 'stale' }, verdict);
  }
  const entry = w.entries()[A];
  assert.equal(entry?.pairing, 'pairing-B');
  assert.equal(entry.correlationId, CORR2, 'the old attempt changed the new person\'s entry');
});

await check('the new pairing\'s manual sync does not settle the old pairing\'s entry — it is simply gone', async () => {
  const w = world();
  await w.queue.enqueue({ serviceLineId: A, correlationId: CORR1, ...PAUSE });
  w.marker = 'pairing-B';
  assert.deepEqual(await w.queue.settle({ serviceLineId: A }), { settled: false });
  assert.deepEqual(w.entries(), {});
});

await check('pairing E: a restart under the SAME pairing resumes the queue', async () => {
  const w = world();
  await w.queue.enqueue({ serviceLineId: A, correlationId: CORR1 });
  w.restart();
  const claim = await w.queue.claim();
  assert.equal(claim.serviceLineId, A);
  assert.equal(claim.correlationId, CORR1);
});

await check('pairing F: a restart after the pairing changed does not resume the old queue', async () => {
  const w = world();
  await w.queue.enqueue({ serviceLineId: A, correlationId: CORR1 });
  await w.queue.enqueue({ serviceLineId: B, correlationId: CORR2, syncNow: false, ...PAUSE });
  w.marker = 'pairing-B';
  w.restart();
  assert.equal(await w.queue.nextDue(), null);
  w.clock.now = EFFECT_DUE;
  assert.equal(await w.queue.claim(), null);
  assert.deepEqual(w.entries(), {});
});

await check('purge drops exactly the entries of other pairings, at once', async () => {
  const w = world();
  await w.queue.enqueue({ serviceLineId: A, correlationId: CORR1 });
  w.marker = 'pairing-B';
  await w.queue.enqueue({ serviceLineId: B, correlationId: CORR2 });
  assert.deepEqual(Object.keys(w.entries()), [B], 'enqueue did not sweep the last pairing');
  w.memory[Q.AUTO_SYNC_KEY][A] = { serviceLineId: A, pairing: 'pairing-A', syncNow: true, dueAt: 0, createdAt: w.clock.now, effect: null, lease: null };
  assert.deepEqual(await w.queue.purge(), { dropped: 1 });
  assert.deepEqual(Object.keys(w.entries()), [B]);
  assert.deepEqual(await w.queue.purge(), { dropped: 0 });
});

await check('holds: only a live lease, with its own token, on an entry of the current pairing', async () => {
  const w = world();
  await w.queue.enqueue({ serviceLineId: A, correlationId: CORR1 });
  const c = await w.queue.claim();
  assert.deepEqual(await w.queue.holds(c), { pairing: 'pairing-A' });
  assert.equal(await w.queue.holds({ ...c, token: 'another' }), null);
  assert.equal(await w.queue.holds({ ...c, serviceLineId: B }), null);
  w.clock.now += Q.LEASE_MS;
  assert.equal(await w.queue.holds(c), null, 'a lapsed lease still sends');
});

await check('a billing contact arriving while a reactivation\'s sync is owed keeps the reactivation\'s correlation', async () => {
  const w = world();
  await w.queue.enqueue({ serviceLineId: A, correlationId: CORR1, operation: 'service_reactivate' });
  const c = await w.queue.claim();
  await w.queue.report({ ...c, verdict: 'retry' });
  await w.queue.enqueue({ serviceLineId: A, correlationId: CORR2, operation: 'billing_contact_create' });
  assert.equal(w.entries()[A].correlationId, CORR1, 'the reactivation would be logged as nobody\'s');
  assert.equal(w.entries()[A].operation, 'service_reactivate');
  const now = await w.queue.claim();
  assert.ok(now, 'the billing contact\'s sync was not due at once');
  assert.equal(now.correlationId, CORR1);
});

await check('otherwise a billing contact\'s sync carries its own correlation; a newer state operation still wins', async () => {
  const w = world();
  await w.queue.enqueue({ serviceLineId: A, correlationId: CORR1, operation: 'billing_contact_keep' });
  assert.equal(w.entries()[A].correlationId, CORR1);
  await w.queue.enqueue({ serviceLineId: A, correlationId: CORR2, operation: 'billing_contact_create' });
  assert.equal(w.entries()[A].correlationId, CORR2);
  await w.queue.enqueue({ serviceLineId: A, correlationId: CORR1, operation: 'service_reactivate' });
  await w.queue.enqueue({ serviceLineId: A, correlationId: CORR2, operation: 'service_pause' });
  assert.equal(w.entries()[A].correlationId, CORR2);
  // An explaining operation whose sync is already done leaves nothing to keep.
  const w2 = world();
  await w2.queue.enqueue({ serviceLineId: A, correlationId: CORR1, ...PAUSE });
  const done = await w2.queue.claim();
  await w2.queue.report({ ...done, verdict: 'done' });
  await w2.queue.enqueue({ serviceLineId: A, correlationId: CORR2, operation: 'billing_contact_create' });
  assert.equal(w2.entries()[A].correlationId, CORR2);
  assert.equal(w2.entries()[A].effect.correlationId, CORR1, 'the scheduled stop lost its own correlation');
});

// ---- the same races through the REAL worker's message handler -------------------------------
//
// background.js loaded with a stubbed `chrome` whose storage also snapshots
// and yields; each "tab" is a message with its own sender. A second import
// over the same storage is a restarted browser.

const TOKEN_A = 'levent-bearer-token-employee-a-0123456789';
const TOKEN_B = 'levent-bearer-token-employee-b-9876543210';
const store = { apiBaseUrl: 'https://levent.test', apiToken: TOKEN_A, opsPairingEpoch: 'pairing-1' };
let listener = null;
let changedListener = null;
/** chrome.storage.onChanged, as Chrome fires it: after the write, with what changed. */
const changed = (keys, before) => {
  const changes = {};
  for (const k of keys) changes[k] = { oldValue: before[k], newValue: store[k] };
  if (changedListener) changedListener(changes, 'local');
};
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
    const before = { ...store };
    for (const [k, v] of Object.entries(items)) store[k] = structuredClone(v);
    changed(Object.keys(items), before);
  },
  remove: async (keys) => {
    const list = Array.isArray(keys) ? keys : [keys];
    const before = { ...store };
    for (const k of list) delete store[k];
    changed(list, before);
  },
};
globalThis.chrome = {
  runtime: { id: 'test', onConnect: { addListener: () => {} }, onMessage: { addListener: (fn) => { listener = fn; } }, getManifest: () => ({ version: '0.8.2' }) },
  storage: { local: area, session: area, onChanged: { addListener: (fn) => { changedListener = fn; } } },
  permissions: { contains: async () => true },
  tabs: { create: async () => ({}) },
};

/** LEVANT, reduced to what these cases need: who called which route with which token. */
const levent = { requests: [], capabilities: null };
let fetches = 0;
globalThis.fetch = async (url, init) => {
  fetches++;
  const route = new URL(url).pathname;
  levent.requests.push({ route, authorization: init.headers.Authorization });
  const respond = (status, json) => ({ ok: status >= 200 && status < 300, status, json: async () => json });
  if (route === '/api/starlink/operations/capabilities') return levent.capabilities || respond(200, { operations: true, provider_sync: { mode: 'live', snapshot_version: 1 } });
  if (route === '/api/starlink/operations/provider-sync') return respond(200, { outcome: 'exact_match', success: true });
  return respond(404, { code: 'not_found' });
};
const settleAll = async () => { for (let i = 0; i < 40; i++) await tick(); };

let instance = 0;
async function startWorker() {
  instance++;
  await import(`${pathToFileURL(path.join(dir, 'background.js')).href}?worker=${instance}`);
  const handle = listener;
  return (message, url = 'https://starlink.com/account/home') => new Promise((resolve) => {
    const keep = handle(message, { tab: { url } }, resolve);
    if (keep !== true) resolve(undefined);
  });
}
const queued = () => store[Q.AUTO_SYNC_KEY] || {};
const clear = () => { delete store[Q.AUTO_SYNC_KEY]; };

let send = await startWorker();

await check('worker A: two tabs enqueue different lines at once — both survive', async () => {
  clear();
  const answers = await Promise.all([
    send({ type: 'opsAutoSync', action: 'enqueue', request: { serviceLineId: A, correlationId: CORR1, operation: 'service_reactivate' } }),
    send({ type: 'opsAutoSync', action: 'enqueue', request: { serviceLineId: B, correlationId: CORR2, operation: 'service_pause' } }),
  ]);
  assert.ok(answers.every((a) => a.ok && a.answer.queued === true));
  assert.deepEqual(Object.keys(queued()).sort(), [A, B]);
});

await check('worker B/C: the same line from two tabs is one entry; two tabs claiming it get it once', async () => {
  clear();
  await Promise.all([
    send({ type: 'opsAutoSync', action: 'enqueue', request: { serviceLineId: A, correlationId: CORR1 } }),
    send({ type: 'opsAutoSync', action: 'enqueue', request: { serviceLineId: A, correlationId: CORR2 } }),
  ]);
  assert.deepEqual(Object.keys(queued()), [A]);
  const claims = await Promise.all([
    send({ type: 'opsAutoSync', action: 'claim', serviceLineId: A }),
    send({ type: 'opsAutoSync', action: 'claim' }),
  ]);
  assert.equal(claims.filter((c) => c.ok && c.answer).length, 1, 'both tabs got the attempt');
});

await check('worker D/F: a report racing a newer enqueue cannot delete it; a stale report is refused', async () => {
  clear();
  await send({ type: 'opsAutoSync', action: 'enqueue', request: { serviceLineId: A, correlationId: CORR1 } });
  const claim = (await send({ type: 'opsAutoSync', action: 'claim', serviceLineId: A })).answer;
  const [newer, done] = await Promise.all([
    send({ type: 'opsAutoSync', action: 'enqueue', request: { serviceLineId: A, correlationId: CORR2 } }),
    send({ type: 'opsAutoSync', action: 'report', serviceLineId: A, token: claim.token, verdict: 'done' }),
    send({ type: 'opsAutoSync', action: 'enqueue', request: { serviceLineId: B, correlationId: CORR2 } }),
  ]);
  assert.ok(newer.ok && done.ok);
  assert.equal(queued()[A]?.correlationId, CORR2);
  assert.ok(B in queued());
});

await check('worker: only a Starlink page may use the queue; malformed asks are refused', async () => {
  clear();
  const foreign = await send({ type: 'opsAutoSync', action: 'enqueue', request: { serviceLineId: A } }, 'https://example.com/');
  assert.equal(foreign.status, 'forbidden');
  // Any Starlink page, like every operations handler: Starlink's own pause and plan dialogs live off /account/.
  const elsewhere = await send({ type: 'opsAutoSync', action: 'nextDue' }, 'https://www.starlink.com/support/manage');
  assert.deepEqual(elsewhere, { ok: true, answer: { nextDue: null } });
  for (const bad of [
    { action: 'drop-everything' },
    { action: 'report', serviceLineId: A, token: 'not-a-uuid', verdict: 'done' },
    { action: 'report', serviceLineId: A, token: CORR1, verdict: 'delete' },
    { action: 'settle' },
  ]) {
    assert.deepEqual(await send({ type: 'opsAutoSync', ...bad }), { ok: false, error: 'bad_request' }, JSON.stringify(bad));
  }
  assert.deepEqual(queued(), {});
});

await check('worker: what is kept is rebuilt key by key — nothing else a tab sends is stored', async () => {
  clear();
  await send({ type: 'opsAutoSync', action: 'enqueue', request: {
    serviceLineId: A, correlationId: CORR1, operation: 'wipe_account', cookie: 'session=secret',
    effect: { kind: 'stopped', effectiveAt: '2026-10-26T00:00:00Z', authorization: 'Bearer x' },
  } });
  const entry = queued()[A];
  assert.equal(entry.operation, null);
  assert.deepEqual(Object.keys(entry.effect).sort(), ['correlationId', 'effectiveAt', 'kind', 'notBefore', 'until']);
  assert.ok(!JSON.stringify(store[Q.AUTO_SYNC_KEY]).includes('secret'));
  assert.ok(!JSON.stringify(store[Q.AUTO_SYNC_KEY]).includes('Bearer'));
});

await check('worker restart: the queue is in storage, not in the worker — a new worker keeps it', async () => {
  clear();
  await send({ type: 'opsAutoSync', action: 'enqueue', request: { serviceLineId: A, correlationId: CORR1 } });
  send = await startWorker();
  const claim = await send({ type: 'opsAutoSync', action: 'claim' });
  assert.equal(claim.answer.serviceLineId, A);
  assert.equal(claim.answer.correlationId, CORR1);
});

await check('the queue never reaches the network: the worker runs no sync of its own', async () => {
  assert.equal(fetches, 0);
});

// ---- pairing changes, through the worker ---------------------------------------------------

const SNAPSHOT = { snapshot_version: 1, client_operation_id: 'c0ffee00-0000-4000-8000-00000000abcd' };
const syncs = () => levent.requests.filter((r) => r.route === '/api/starlink/operations/provider-sync');
const enqueueA = () => send({ type: 'opsAutoSync', action: 'enqueue', request: { serviceLineId: A, correlationId: CORR1, operation: 'service_pause',
  effect: { kind: 'stopped', effectiveAt: '2026-10-26T00:00:00Z' } } });
/** Pairing A again, with nothing kept, as each case starts. */
const pairAsA = async () => {
  await area.set({ apiToken: TOKEN_A, opsPairingEpoch: `pairing-A-${Math.random()}` });
  await settleAll();
  clear();
  levent.requests.length = 0;
  levent.capabilities = null;
};

await check('an automatic sync is sent with the token of the pairing whose lease it holds (control)', async () => {
  await pairAsA();
  await enqueueA();
  const claim = (await send({ type: 'opsAutoSync', action: 'claim' })).answer;
  const res = await send({ type: 'opsProviderSync', snapshot: SNAPSHOT, autoSync: { serviceLineId: A, token: claim.token } });
  assert.equal(res.ok, true, JSON.stringify(res));
  assert.deepEqual(syncs().map((r) => r.authorization), [`Bearer ${TOKEN_A}`]);
});

await check('re-paired between the claim and the sync: nothing is sent — not under the new token, not under the old', async () => {
  await pairAsA();
  await enqueueA();
  const claim = (await send({ type: 'opsAutoSync', action: 'claim' })).answer;
  await area.set({ apiToken: TOKEN_B, opsPairingEpoch: 'pairing-employee-b' }); // options.js: one call, token and marker
  const res = await send({ type: 'opsProviderSync', snapshot: SNAPSHOT, autoSync: { serviceLineId: A, token: claim.token } });
  assert.equal(res.error, 'auto_sync_superseded');
  assert.deepEqual(syncs(), [], 'the last person\'s sync reached LEVANT');
});

/** Re-pair to B the moment the worker reads storage for `keys` — once. */
const rePairOn = (keys) => {
  const realGet = area.get;
  area.get = async (asked) => {
    const list = Array.isArray(asked) ? asked : [asked];
    if (keys.every((k) => list.includes(k)) && list.length === keys.length) {
      area.get = realGet;
      await area.set({ apiToken: TOKEN_B, opsPairingEpoch: 'pairing-employee-b' });
    }
    return realGet(asked);
  };
  return () => { area.get = realGet; };
};

await check('re-paired after the lease check but before the token read: the marker read WITH the token refuses it', async () => {
  await pairAsA();
  await enqueueA();
  const claim = (await send({ type: 'opsAutoSync', action: 'claim' })).answer;
  const restore = rePairOn(['apiBaseUrl', 'apiToken', 'opsPairingEpoch']);
  try {
    const res = await send({ type: 'opsProviderSync', snapshot: SNAPSHOT, autoSync: { serviceLineId: A, token: claim.token } });
    assert.equal(res.error, 'auto_sync_superseded');
  } finally {
    restore();
  }
  assert.deepEqual(syncs(), [], 'the sync went out under the new pairing\'s token');
});

await check('re-paired after the token was read: the sync goes out as the person it belongs to, never as the next', async () => {
  await pairAsA();
  await enqueueA();
  const claim = (await send({ type: 'opsAutoSync', action: 'claim' })).answer;
  // opsSettings() reads exactly these two keys; the gate's read has already happened.
  const restore = rePairOn(['apiBaseUrl', 'apiToken']);
  try {
    await send({ type: 'opsProviderSync', snapshot: SNAPSHOT, autoSync: { serviceLineId: A, token: claim.token } });
  } finally {
    restore();
  }
  assert.deepEqual(syncs().map((r) => r.authorization), [`Bearer ${TOKEN_A}`]);
});

await check('a lapsed lease does not send either; a manual sync, which has none, still does', async () => {
  await pairAsA();
  await enqueueA();
  const claim = (await send({ type: 'opsAutoSync', action: 'claim' })).answer;
  const realNow = Date.now;
  Date.now = () => realNow() + Q.LEASE_MS + 1000;
  try {
    const res = await send({ type: 'opsProviderSync', snapshot: SNAPSHOT, autoSync: { serviceLineId: A, token: claim.token } });
    assert.equal(res.error, 'auto_sync_superseded');
  } finally {
    Date.now = realNow;
  }
  assert.deepEqual(syncs(), []);
  assert.equal((await send({ type: 'opsProviderSync', snapshot: SNAPSHOT })).ok, true);
  assert.equal((await send({ type: 'opsProviderSync', snapshot: SNAPSHOT, autoSync: { serviceLineId: A, token: 'nope' } })).error, 'bad_request');
});

await check('G: Unpair — the kept syncs are dropped at once, and never claimed', async () => {
  await pairAsA();
  await enqueueA();
  // options.js onUnpair(): the token goes, then a new marker.
  await area.remove('apiToken');
  await area.set({ opsPairingEpoch: 'pairing-after-unpair' });
  await settleAll();
  assert.deepEqual(queued(), {}, 'Unpair left the last person\'s syncs in place');
  assert.equal((await send({ type: 'opsAutoSync', action: 'claim' })).answer, null);
});

await check('H: an expired token (endPairing) drops the kept syncs, scheduled stop included', async () => {
  await pairAsA();
  await enqueueA();
  levent.capabilities = { ok: false, status: 401, json: async () => ({ code: 'token_expired' }) };
  const caps = await send({ type: 'opsCapabilities' });
  assert.equal(caps.error, 'reconnect_required');
  await settleAll();
  assert.equal(store.apiToken, undefined, 'endPairing did not run');
  assert.deepEqual(queued(), {});
  assert.equal((await send({ type: 'opsAutoSync', action: 'nextDue' })).answer.nextDue, null);
});

await check('I: a second token saved over the pairing starts a new one and inherits nothing', async () => {
  await pairAsA();
  await enqueueA();
  await area.set({ apiToken: TOKEN_B, opsPairingEpoch: 'pairing-second-token' }); // pairToken(): one call
  await settleAll();
  assert.deepEqual(queued(), {});
  await send({ type: 'opsAutoSync', action: 'enqueue', request: { serviceLineId: B, correlationId: CORR2 } });
  assert.equal(queued()[B].pairing, 'pairing-second-token');
  const claim = (await send({ type: 'opsAutoSync', action: 'claim' })).answer;
  assert.equal(claim.serviceLineId, B);
  assert.equal((await send({ type: 'opsProviderSync', snapshot: SNAPSHOT, autoSync: { serviceLineId: B, token: claim.token } })).ok, true);
  assert.deepEqual(syncs().map((r) => r.authorization), [`Bearer ${TOKEN_B}`]);
});

await check('the lazy guard holds without the prompt purge: a pairing change the worker never heard of still drops', async () => {
  await pairAsA();
  await enqueueA();
  store.opsPairingEpoch = 'pairing-written-while-the-worker-slept'; // no onChanged fired
  assert.ok(A in queued());
  assert.equal((await send({ type: 'opsAutoSync', action: 'claim' })).answer, null);
  assert.deepEqual(queued(), {});
});

if (failures.length > 0) {
  console.error(`\n${failures.length} auto-sync-queue case(s) failed`);
  process.exit(1);
}

console.log(`\n${passed} cases passed`);
