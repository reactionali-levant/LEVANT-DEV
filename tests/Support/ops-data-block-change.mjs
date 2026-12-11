/*
 * Priority (data-block) writes, executed against a SIMULATED provider.
 *
 * Nothing here reaches Starlink. The documents are shaped like the read-only
 * capture of M2049 (2026-10-31); the simulated provider applies each write
 * the way Starlink's own page code says it behaves — bulk-reserved blocks
 * renew from the next cycle, a switch puts the line on the base with a pool —
 * so the whole decide → build → write → read back sequence runs, and every
 * request is checked to the byte. What this cannot prove is Starlink's real
 * answer: that needs an owner-authorised test (DECISIONS, open).
 *
 * Called by `UnifiedExtensionPackageTest`, which fails if this exits non-zero.
 *
 * argv: <path to the extension directory>
 */

import { strict as assert } from 'node:assert';
import { pathToFileURL } from 'node:url';
import path from 'node:path';

const dir = process.argv[2];
// provider-snapshot.js first: the Priority rules judge the cycle through its one rule (cycleOfPool).
for (const file of ['strings.js', 'ops/provider-snapshot.js', 'ops/line-state.js', 'ops/reactivation.js', 'ops/operation-events.js', 'ops/plan-change.js', 'ops/data-block-change.js', 'ops/plan-change-flow.js']) {
  await import(pathToFileURL(path.join(dir, file)).href);
}
const D = globalThis.OPS_DATA_BLOCK_CHANGE;
const F = globalThis.OPS_PLAN_CHANGE_FLOW;
assert.ok(D, 'data-block-change.js did not publish OPS_DATA_BLOCK_CHANGE');
assert.ok(F && typeof F.runDataBlocks === 'function', 'plan-change-flow.js did not publish runDataBlocks');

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

const REF = '1afaf4aa-d347-4c1c-9cfd-7f2ffdcbb337';
const POOL = 'DP-DF-ac64f567-0fe7-4255-9996-cc69e8c410b5';
const ROAM = 'cy-consumer-subscription-roam-100-0526';
const BASE = 'cy-consumer-local-priority-terminal-access-fee';
const B50 = 'cy-consumer-local-priority-50gb-data-block';
const B500 = 'cy-consumer-local-priority-500gb-data-block';
const GB50 = 50000000000;
// M2049's cycle end: this cycle's recurring blocks expire, the reserved ones renew.
const CYCLE_END = '2026-11-21T00:00:00+00:00';
const GB500 = 500000000000;

const blockProducts = () => ({
  subscriptionProductId: BASE, isMultiServiceLine: false, dataProductType: 'Land',
  overageTopUpProduct: { productId: 'cy-consumer-local-priority-50gb-data-topup', price: 16.81, customerFacingPrice: 20, dataAmount: GB50 },
  recurringTopUpProducts: [
    { productId: B50, price: 16.81, customerFacingPrice: 20, proratedPrice: 13.15, isoCurrencyCode: 'EUR', dataAmount: GB50 },
    { productId: B500, price: 84.03, customerFacingPrice: 100, proratedPrice: 65.73, isoCurrencyCode: 'EUR', dataAmount: GB500 },
  ],
});

/** A simulated Starlink: one line, its offers, and its pool, mutated only by the two writes. */
function provider({ onPriority = false, reserved = { [B500]: 1 }, thisCycle = reserved } = {}) {
  const state = {
    productId: onPriority ? BASE : ROAM,
    delayedProductId: null,
    dataPoolId: onPriority ? POOL : null,
    reserved: { ...reserved },
    thisCycle: { ...thisCycle },
    writes: [],
  };
  return {
    state,
    serviceLine: () => ({ content: { subscription: {
      subscriptionReferenceId: REF, productId: state.productId, delayedProductId: state.delayedProductId,
      dataPoolId: state.dataPoolId, delayedDataPoolId: null, consumeFromPool: state.dataPoolId !== null,
      active: true, isPaused: false, isSuspended: false, isStandby: false, isStandbyPending: false,
      canChangeService: true, canResumeService: false, endDate: null, pendingActivation: false,
    } } }),
    changeOptions: () => ({ content: {
      currentProduct: { productId: state.productId, ...(state.productId === BASE ? { dataBlockProducts: blockProducts() } : {}) },
      pendingProduct: null,
      changeOptions: [
        { productResponse: { productId: ROAM, name: 'Roam 100', isStandby: false }, variants: [{ effectiveTimestamp: null, immediateCharges: [], recurringCharges: [] }] },
        { productResponse: { productId: BASE, name: 'Local Priority', isStandby: false, dataBlockProducts: blockProducts() },
          variants: [
            { effectiveTimestamp: null,
              immediateCharges: [{ productId: B50, amount: 13.15, isoCurrencyCode: 'EUR', effectiveTimestamp: null }, { productId: B500, amount: 65.73, isoCurrencyCode: 'EUR', effectiveTimestamp: null }],
              recurringCharges: [{ productId: BASE, amount: 25, isoCurrencyCode: 'EUR', effectiveTimestamp: '2026-11-21T00:00:00+00:00' }, { productId: B500, amount: 100, isoCurrencyCode: 'EUR', effectiveTimestamp: '2026-11-21T00:00:00+00:00' }] },
            { effectiveTimestamp: '2026-11-21T00:00:00+00:00', immediateCharges: [], recurringCharges: [] },
          ] },
        { productResponse: { productId: 'cy-standby-mode', isStandby: true }, variants: [] },
      ],
    } }),
    dataPool: () => (state.dataPoolId === null ? null : { content: {
      dataPoolId: state.dataPoolId, productId: BASE, dataProductType: 'Land', automaticTopUpEnabled: false,
      reservedDataBlocks: Object.entries(state.reserved).map(([id, n]) => ({ topUpProductId: id, reservedUnits: n, dataPerTopUp: id === B50 ? GB50 : GB500, dataUnitType: 'Bytes' })),
      dataBlocks: Object.entries(state.thisCycle).map(([id, n]) => ({ topUpProductId: id, topUpCount: n, dataBlockType: 'RecurringPerBillingCycle', archivedDate: null, expirationDate: CYCLE_END })),
    } }),
    /** The two writes, as Starlink's page code says they act. Anything else is refused. */
    /** The Extension's one POST door: `{path, body}`, the body a JSON string. */
    send(request) {
      state.writes.push(request);
      const body = JSON.parse(request.body);
      const update = /^\/api\/webagg\/v1\/public\/subscriptions\/line\/([^/]+)\/product\/([^/]+)\/update\?schedule=(true|false)$/.exec(request.path);
      const bulk = /^\/api\/accounts\/v1\/accounts\/public\/data-pool\/([^/]+)\/bulk-reserved-data-blocks$/.exec(request.path);
      if (update && update[1] === REF) {
        const counts = Object.fromEntries(body.recurringDataBlocks.map((b) => [b.productId, b.count]));
        if (update[3] === 'true') state.delayedProductId = decodeURIComponent(update[2]);
        else { state.productId = decodeURIComponent(update[2]); state.dataPoolId = POOL; state.thisCycle = counts; }
        state.reserved = counts;
        return { status: 200, json: { isValid: true, errors: [] } };
      }
      if (bulk && decodeURIComponent(bulk[1]) === state.dataPoolId) {
        state.reserved = Object.fromEntries(body.filter((b) => b.reservedUnits > 0).map((b) => [b.topUpProductId, b.reservedUnits]));
        return { status: 200, json: { isValid: true, errors: [] } };
      }
      return { status: 404, json: { isValid: false, errors: [{ errorCode: 'NOT_FOUND' }] } };
    },
  };
}

const switchRequest = (timing = 'immediate', target = [{ product_id: B500, count: 1 }]) => ({
  reference: 'REQ-1', revision: 3, current_plan_id: 7, target_plan_id: 9, current_plan_name: 'باقة 100 GB', target_plan_name: 'أولوية محلية 500',
  automated_execution_enabled: true,
  commercial_selection: { plan_id: 9, plan_change_timing: timing, configuration_id: 41 },
  data_blocks: { kind: 'switch', target },
});
const recurringRequest = (target = [{ product_id: B50, count: 0 }, { product_id: B500, count: 2 }], current = [{ product_id: B500, count: 1 }]) => ({
  reference: 'REQ-2', revision: 1, current_plan_id: 9, target_plan_id: 9, current_plan_name: 'أولوية محلية 500', target_plan_name: 'أولوية محلية 1000',
  automated_execution_enabled: true,
  commercial_selection: { plan_id: 9, plan_change_timing: 'next_cycle', configuration_id: 42 },
  data_blocks: { kind: 'recurring', target, current },
});
const packages = (p, currentPlanId) => ({
  currentProductId: p.state.productId, currentPlanId,
  offered: { [BASE]: { source: 'commercial_mapping', commercial_plan_id: 9 }, [ROAM]: { source: 'known_product_id' } },
});
// The read's own time, as the extension's read records it — the moment the
// cycle is judged at (the flow's fake readState below reads at the same time).
const READ_AT = '2026-10-31T15:33:25.000Z';
const read = (p, request, planId) => ({ serviceLine: p.serviceLine(), changeOptions: p.changeOptions(), dataPool: p.dataPool(), request, packages: packages(p, planId), observedAt: READ_AT });

await check('LEVANT\'s request is read for shape, never trusted past it', () => {
  assert.equal(D.requestOf(switchRequest()).kind, 'switch');
  assert.equal(D.requestOf(recurringRequest()).kind, 'recurring');
  assert.equal(D.requestOf({ ...switchRequest(), data_blocks: undefined }), null);
  assert.equal(D.requestOf(switchRequest('immediate', [{ product_id: B500, count: 0 }])), null, 'an all-zero configuration');
  assert.equal(D.requestOf(switchRequest('immediate', [{ product_id: B500, count: 41 }])), null, 'more than Starlink\'s own 40');
  assert.equal(D.requestOf(switchRequest('immediate', [{ product_id: 'CY BAD', count: 1 }])), null);
  const nowRecurring = recurringRequest();
  nowRecurring.commercial_selection.plan_change_timing = 'immediate';
  assert.equal(D.requestOf(nowRecurring), null, 'a monthly change is from the next cycle only');
  assert.equal(D.requestOf({ ...switchRequest(), target_plan_id: 7 }), null, 'a switch to the same plan');
});

await check('switch to Priority: the exact write Starlink\'s page sends, counts above zero only', () => {
  const p = provider();
  const result = D.evaluate(read(p, switchRequest('immediate', [{ product_id: B50, count: 0 }, { product_id: B500, count: 1 }]), 7));
  assert.ok(result.ok, JSON.stringify(result.reasons));
  assert.deepEqual(D.buildRequest(result.plan), {
    path: `/api/webagg/v1/public/subscriptions/line/${REF}/product/${BASE}/update?schedule=false`,
    body: JSON.stringify({ recurringDataBlocks: [{ productId: B500, count: 1 }] }),
  });
  // Starlink's own lines for what is sold, as it states them — never a sum.
  assert.deepEqual(result.plan.immediateCharges.map((c) => [c.productId, c.amount]), [[B500, 65.73]]);
  const next = D.evaluate(read(p, switchRequest('next_cycle'), 7));
  assert.ok(next.ok);
  assert.ok(D.buildRequest(next.plan).path.endsWith('?schedule=true'));
});

await check('switch to Priority is refused from a pooled line, an unnamed target, an unsold block, or another plan', () => {
  const pooled = provider({ onPriority: true });
  assert.ok(D.evaluate(read(pooled, switchRequest(), 9)).reasons.includes(D.REASONS.PLAN_CHANGED_SINCE_REQUEST));
  const fromPool = read(pooled, switchRequest(), 7);
  fromPool.packages.currentPlanId = 7;
  assert.ok(D.evaluate(fromPool).reasons.includes(D.REASONS.LINE_HAS_POOL), 'from Priority is not built');
  const p = provider();
  const unnamed = read(p, switchRequest(), 7);
  unnamed.packages.offered[BASE] = { source: 'unknown' };
  assert.deepEqual(D.evaluate(unnamed).reasons, [D.REASONS.TARGET_NOT_OFFERED]);
  assert.deepEqual(D.evaluate(read(p, switchRequest('immediate', [{ product_id: 'cy-consumer-local-priority-1tb-data-block', count: 1 }]), 7)).reasons, [D.REASONS.BLOCKS_NOT_OFFERED]);
  const noNow = read(p, switchRequest(), 7);
  noNow.changeOptions.content.changeOptions[1].variants = noNow.changeOptions.content.changeOptions[1].variants.filter((v) => v.effectiveTimestamp !== null);
  assert.deepEqual(D.evaluate(noNow).reasons, [D.REASONS.TIMING_NOT_OFFERED]);
});

await check('monthly blocks: the exact bulk write, every size, zeros included, never this month', () => {
  const p = provider({ onPriority: true });
  const result = D.evaluate(read(p, recurringRequest(), 9));
  assert.ok(result.ok, JSON.stringify(result.reasons));
  assert.deepEqual(D.buildRequest(result.plan), {
    path: `/api/accounts/v1/accounts/public/data-pool/${POOL}/bulk-reserved-data-blocks`,
    body: JSON.stringify([
      { dataPoolId: POOL, topUpProductId: B50, dataUnitType: 'Bytes', dataPerTopUp: GB50, reservedUnits: 0, applyToCurrentMonth: false },
      { dataPoolId: POOL, topUpProductId: B500, dataUnitType: 'Bytes', dataPerTopUp: GB500, reservedUnits: 2, applyToCurrentMonth: false },
    ]),
  });
});

await check('a monthly change applies when Starlink says this cycle ends — one date, or nothing is guessed', () => {
  const p = provider({ onPriority: true });
  assert.equal(D.evaluate(read(p, recurringRequest(), 9)).plan.effectiveTimestamp, CYCLE_END);
  // No block dated: which blocks are this cycle's cannot be said, so the one
  // cycle rule refuses before any end date is looked for (it used to fall
  // through to "cycle end unknown" — the stronger refusal replaced it).
  const none = read(p, recurringRequest(), 9);
  for (const b of none.dataPool.content.dataBlocks) delete b.expirationDate;
  assert.deepEqual(D.evaluate(none).reasons, ['current_cycle_block_undated']);
  const two = provider({ onPriority: true, reserved: { [B50]: 1, [B500]: 1 }, thisCycle: { [B50]: 1, [B500]: 1 } });
  const split = read(two, recurringRequest(undefined, [{ product_id: B50, count: 1 }, { product_id: B500, count: 1 }]), 9);
  split.dataPool.content.dataBlocks[0].expirationDate = '2026-12-21T00:00:00+00:00';
  assert.deepEqual(D.evaluate(split).reasons, [D.REASONS.CYCLE_END_UNKNOWN], 'two cycle ends');
});

await check('monthly blocks are refused when Starlink\'s now is not LEVANT\'s now, or a change is already scheduled', () => {
  const moved = provider({ onPriority: true, reserved: { [B500]: 3 }, thisCycle: { [B500]: 3 } });
  assert.deepEqual(D.evaluate(read(moved, recurringRequest(), 9)).reasons, [D.REASONS.CONFIGURATION_CHANGED]);
  const pending = provider({ onPriority: true, reserved: { [B500]: 1 }, thisCycle: { [B50]: 1 } });
  assert.deepEqual(D.evaluate(read(pending, recurringRequest(), 9)).reasons, [D.REASONS.CHANGE_PENDING]);
  const other = provider({ onPriority: true });
  const swapped = read(other, recurringRequest(), 9);
  swapped.dataPool.content.dataPoolId = 'DP-DF-00000000';
  assert.ok(D.evaluate(swapped).reasons.includes(D.REASONS.POOL_CHANGED));
  const roam = provider();
  assert.ok(D.evaluate(read(roam, recurringRequest(), 9)).reasons.includes(D.REASONS.LINE_HAS_NO_POOL));
});

await check('after Confirm: a moved price asks again, a moved pool stops everything', () => {
  const p = provider();
  const confirmed = D.evaluate(read(p, switchRequest(), 7)).plan;
  const fresh = read(p, switchRequest(), 7);
  fresh.changeOptions.content.changeOptions[1].variants[0].immediateCharges[1].amount = 70.01;
  const pre = D.preflight({ request: switchRequest(), confirmed }, fresh);
  assert.equal(pre.kind, 'price_changed');
  assert.deepEqual(pre.changed, ['immediate_charges']);
  assert.ok(D.preflight({ request: switchRequest(), confirmed }, read(p, switchRequest(), 7)).ok);

  const q = provider({ onPriority: true });
  const monthly = D.evaluate(read(q, recurringRequest(), 9)).plan;
  q.state.dataPoolId = 'DP-DF-11111111';
  const after = read(q, recurringRequest(), 9);
  after.dataPool.content.dataPoolId = 'DP-DF-11111111';
  assert.equal(D.preflight({ request: recurringRequest(), confirmed: monthly }, after).kind, 'state_changed');
});

await check('simulated provider: decide, write ONCE, read back — scheduled first, final only when this cycle holds it', () => {
  const p = provider({ onPriority: true });
  const plan = D.evaluate(read(p, recurringRequest(), 9)).plan;
  const answer = p.send(D.buildRequest(plan));
  assert.equal(answer.status, 200);
  assert.equal(p.state.writes.length, 1);
  assert.deepEqual(D.verify(plan, { serviceLine: p.serviceLine(), dataPool: p.dataPool(), observedAt: READ_AT }), { verified: true, scheduled: true, reason: null });
  // The next cycle starts: this cycle's blocks become the reserved ones.
  p.state.thisCycle = { ...p.state.reserved };
  assert.deepEqual(D.verify(plan, { serviceLine: p.serviceLine(), dataPool: p.dataPool(), observedAt: READ_AT }), { verified: true, scheduled: false, reason: null });

  const s = provider();
  const sw = D.evaluate(read(s, switchRequest(), 7)).plan;
  s.send(D.buildRequest(sw));
  assert.deepEqual(D.verify(sw, { serviceLine: s.serviceLine(), dataPool: s.dataPool(), observedAt: READ_AT }), { verified: true, scheduled: false, reason: null });
  // Reserved, but nothing renewing THIS cycle yet: not final. The one cycle
  // rule says so by name (`current_cycle_empty`; it read 'blocks_differ'
  // before the rule was shared) — still never verified.
  s.state.thisCycle = {};
  assert.deepEqual(D.verify(sw, { serviceLine: s.serviceLine(), dataPool: s.dataPool(), observedAt: READ_AT }), { verified: false, reason: 'current_cycle_empty' });
  // Renewing other blocks than the target: the old answer, still.
  s.state.thisCycle = { [B50]: 1 };
  assert.deepEqual(D.verify(sw, { serviceLine: s.serviceLine(), dataPool: s.dataPool(), observedAt: READ_AT }), { verified: false, reason: 'blocks_differ' });

  const n = provider();
  const later = D.evaluate(read(n, switchRequest('next_cycle'), 7)).plan;
  n.send(D.buildRequest(later));
  assert.deepEqual(D.verify(later, { serviceLine: n.serviceLine(), dataPool: n.dataPool(), observedAt: READ_AT }), { verified: true, scheduled: true, reason: null });
});

await check('a write that did not land proves nothing', () => {
  const p = provider({ onPriority: true });
  const plan = D.evaluate(read(p, recurringRequest(), 9)).plan;
  assert.deepEqual(D.verify(plan, { serviceLine: p.serviceLine(), dataPool: p.dataPool(), observedAt: READ_AT }), { verified: false, reason: 'not_changed' });
  assert.deepEqual(D.verify(plan, { serviceLine: p.serviceLine(), dataPool: null, observedAt: READ_AT }), { verified: false, reason: 'unreadable' });
  const wrongLine = p.serviceLine();
  wrongLine.content.subscription.subscriptionReferenceId = 'another-reference';
  assert.deepEqual(D.verify(plan, { serviceLine: wrongLine, dataPool: p.dataPool(), observedAt: READ_AT }), { verified: false, reason: 'reference_changed' });
});

await check('LEVANT\'s grant must be exactly what was confirmed, and the request still the same', () => {
  const p = provider({ onPriority: true });
  const plan = D.evaluate(read(p, recurringRequest(), 9)).plan;
  const grant = { kind: 'recurring', baseProductId: BASE, dataPoolId: POOL, blocks: [{ product_id: B50, count: 0 }, { product_id: B500, count: 2 }] };
  assert.ok(D.grantMatches(grant, plan));
  assert.ok(!D.grantMatches({ ...grant, blocks: [{ product_id: B500, count: 3 }] }, plan), 'another count');
  assert.ok(!D.grantMatches({ ...grant, dataPoolId: 'DP-DF-00000000' }, plan), 'another pool');
  assert.ok(!D.grantMatches({ ...grant, kind: 'switch' }, plan), 'another kind');
  assert.ok(!D.grantMatches(null, plan));
  assert.ok(D.sameRequest(recurringRequest(), recurringRequest()));
  assert.ok(!D.sameRequest(recurringRequest(), recurringRequest([{ product_id: B500, count: 3 }])), 'other blocks');
  assert.ok(!D.sameRequest(recurringRequest(), { ...recurringRequest(), revision: 2 }), 'another revision');
});

// ---- the sequence: plan-change-flow.js's runDataBlocks, on the simulated provider ----------

const CORRELATION = 'c0ffee00-0000-4000-8000-0000000000db';
const grantFor = (plan) => ({ state: 'granted', execution: { id: 'e0e0e0e0-0000-4000-8000-0000000000db', correlationId: CORRELATION, dataBlocks: {
  kind: plan.kind, baseProductId: plan.baseProductId, dataPoolId: plan.dataPoolId || null,
  blocks: plan.blocks.map((b) => ({ product_id: b.productId, count: b.count })),
} } });

/**
 * The flow's `io`, every effect a fake: `send` is the simulated provider's,
 * so the number of calls to it IS the number of provider writes. `claim` is
 * LEVANT's answer (a value, or a function of the confirmed plan), `answer`
 * overrides what the provider says to the write.
 */
function harness(p, { request, planId, levant = null, answers = [true], claim = 'match', answer = null, between = null } = {}) {
  const order = [];
  const calls = { sends: [], claims: [], results: [], reports: [], followUps: [], syncs: [], confirms: [], reads: 0, guard: [] };
  const open = { state: 'ok', request, accountNumber: '2049' };
  const io = {
    serviceLineId: 'SL-DF-17356958-50867-26',
    currentServiceLineId: () => 'SL-DF-17356958-50867-26',
    recentlyChanged: async () => false,
    setGuard: async (on) => { calls.guard.push(on); },
    levantRequest: async () => {
      order.push('levant');
      return levant ? levant(order.filter((o) => o === 'levant').length) : open;
    },
    readState: async () => {
      calls.reads++;
      order.push('read');
      if (calls.reads === 2 && between) between(p);
      return { serviceLine: p.serviceLine(), changeOptions: p.changeOptions(), dataPool: p.dataPool(), observedAt: '2026-10-31T15:33:25.000Z' };
    },
    levantPlans: async () => packages(p, planId),
    now: () => Date.parse('2026-10-31T15:33:30Z'),
    confirm: async (arg) => {
      calls.confirms.push(arg);
      order.push('confirm');
      return answers.length ? answers.shift() : false;
    },
    recordContext: async () => ({ serviceLineId: 'SL-DF-17356958-50867-26' }),
    claim: async (approved, products) => {
      calls.claims.push(products);
      order.push('claim');
      const confirmed = calls.confirms[calls.confirms.length - 1].plan;
      if (claim === 'match') return grantFor(confirmed);
      return typeof claim === 'function' ? claim(confirmed) : claim;
    },
    send: async (req) => {
      calls.sends.push(req);
      order.push('send');
      const out = p.send(req);
      return answer || { reached: true, status: out.status, json: out.json };
    },
    verifyDataBlocks: async (plan) => {
      order.push('verify');
      return D.verify(plan, { serviceLine: p.serviceLine(), dataPool: p.dataPool(), observedAt: READ_AT });
    },
    result: async (execution, outcome, details) => { calls.results.push({ outcome, details }); order.push('result:' + outcome); return { ok: true }; },
    report: async (event) => { calls.reports.push(event); order.push('report:' + event.result); return { ok: true }; },
    rememberCorrelation: async () => { order.push('correlate'); },
    sync: async (id) => { calls.syncs.push(id); order.push('sync'); return { answered: true, view: { ok: true, text: 'ok' } }; },
    followUp: async (id, proof) => { calls.followUps.push({ id, proof }); order.push('followUp'); return { answered: false, queued: true }; },
    progress: () => {},
  };
  return { io, calls, order };
}

const nothingSent = (outcome, calls, state) => {
  assert.equal(calls.sends.length, 0, 'a provider write was sent');
  assert.equal(calls.reports.length, 0, 'an operation was recorded for a write that never happened');
  assert.equal(outcome.state, state);
};

await check('monthly blocks, through the real flow: confirm, read again, LEVANT again, CLAIM, ONE write — scheduled, never a follow-up', async () => {
  const p = provider({ onPriority: true });
  const { io, calls, order } = harness(p, { request: recurringRequest(), planId: 9 });
  const outcome = await F.run(io);
  assert.equal(outcome.state, 'scheduled');
  assert.equal(calls.sends.length, 1);
  assert.ok(calls.sends[0].path.endsWith('/bulk-reserved-data-blocks'));
  assert.deepEqual(order.slice(0, 6), ['levant', 'read', 'confirm', 'read', 'levant', 'claim']);
  assert.ok(order.indexOf('claim') < order.indexOf('send'), 'written before LEVANT granted it');
  assert.deepEqual(calls.results.map((r) => r.outcome), ['scheduled']);
  // The pool is in the claim's evidence, the base is the target product.
  assert.equal(calls.claims[0].targetProductId, BASE);
  assert.equal(calls.claims[0].eligibility.data_pool_id, POOL);
  assert.equal(calls.claims[0].eligibility.timing, 'next_cycle');
  // LEVANT refuses a next-cycle claim without a future date: Starlink's own.
  assert.equal(calls.claims[0].eligibility.effective_at, CYCLE_END);
  // The product never moves on a monthly change, so a follow-up by product would prove nothing.
  assert.deepEqual(calls.followUps, []);
  assert.deepEqual(calls.syncs, []);
});

await check('switch to Priority, immediate: the update write once, verified, then synced', async () => {
  const p = provider();
  const { io, calls, order } = harness(p, { request: switchRequest(), planId: 7 });
  const outcome = await F.run(io);
  assert.equal(outcome.state, 'verified');
  assert.equal(calls.sends.length, 1);
  assert.ok(calls.sends[0].path.includes(`/product/${BASE}/update?schedule=false`));
  assert.equal(calls.claims[0].eligibility.data_pool_id, null);
  assert.equal(calls.claims[0].eligibility.effective_at, null);
  // Never `verified` on this read's word: the correlated sync is LEVANT's proof.
  assert.deepEqual(calls.results.map((r) => r.outcome), ['verification_unknown']);
  assert.deepEqual(calls.syncs, [CORRELATION]);
  assert.ok(order.indexOf('verify') < order.indexOf('result:verification_unknown'));
  assert.ok(order.indexOf('result:verification_unknown') < order.indexOf('sync'));
});

await check('LEVANT refuses the claim — its write flag off — and nothing is sent', async () => {
  const p = provider({ onPriority: true });
  const { io, calls } = harness(p, { request: recurringRequest(), planId: 9, claim: { state: 'refused', reason: 'configurable_execution_unproven' } });
  const outcome = await F.run(io);
  nothingSent(outcome, calls, 'claim_refused');
  assert.equal(outcome.reason, 'configurable_execution_unproven');
  assert.deepEqual(calls.results, []);
  assert.deepEqual(p.state.writes, []);
});

await check('a grant for other blocks than the confirmation showed sends nothing, and LEVANT is told', async () => {
  const p = provider({ onPriority: true });
  const other = (plan) => {
    const g = grantFor(plan);
    g.execution.dataBlocks.blocks = [{ product_id: B500, count: 3 }];
    return g;
  };
  const { io, calls } = harness(p, { request: recurringRequest(), planId: 9, claim: other });
  const outcome = await F.run(io);
  nothingSent(outcome, calls, 'request_changed');
  assert.deepEqual(calls.results.map((r) => r.outcome), ['refused']);
  // A grant with no data-block answer at all — an older server — is no match either.
  const q = provider({ onPriority: true });
  const bare = harness(q, { request: recurringRequest(), planId: 9, claim: { state: 'granted', execution: { id: 'x', correlationId: CORRELATION } } });
  nothingSent(await F.run(bare.io), bare.calls, 'request_changed');
});

await check('Cancel, a moved pool, a changed request: no claim and no write', async () => {
  const cancelled = harness(provider({ onPriority: true }), { request: recurringRequest(), planId: 9, answers: [false] });
  nothingSent(await F.run(cancelled.io), cancelled.calls, 'cancelled');
  assert.deepEqual(cancelled.calls.claims, []);

  const moved = harness(provider({ onPriority: true }), { request: recurringRequest(), planId: 9, between: (p) => { p.state.reserved = { [B500]: 2 }; } });
  const outcome = await F.run(moved.io);
  nothingSent(outcome, moved.calls, 'state_changed');
  assert.deepEqual(outcome.reasons, [D.REASONS.CONFIGURATION_CHANGED]);
  assert.deepEqual(moved.calls.claims, []);

  const revised = harness(provider({ onPriority: true }), {
    request: recurringRequest(), planId: 9,
    levant: (n) => ({ state: 'ok', request: n === 1 ? recurringRequest() : { ...recurringRequest(), revision: 2 }, accountNumber: '2049' }),
  });
  nothingSent(await F.run(revised.io), revised.calls, 'request_changed');
  assert.deepEqual(revised.calls.claims, []);

  for (const hold of ['in_progress', 'unresolved', 'scheduled', 'verified']) {
    const held = harness(provider({ onPriority: true }), { request: { ...recurringRequest(), execution: hold }, planId: 9 });
    const h = await F.run(held.io);
    nothingSent(h, held.calls, 'claim_refused');
    assert.equal(h.hold, hold);
    assert.equal(held.calls.reads, 0, 'a held request was read for a second write');
  }
});

await check('Starlink saying no is a refusal; any other answer is left to the read-back, and nothing is sent twice', async () => {
  const no = harness(provider({ onPriority: true }), { request: recurringRequest(), planId: 9, answer: { reached: true, status: 400, json: { isValid: false, errors: [{ errorCode: 'INVALID_QUANTITY' }] } } });
  const refused = await F.run(no.io);
  assert.equal(refused.state, 'refused');
  assert.deepEqual(no.calls.results.map((r) => r.outcome), ['refused']);
  assert.equal(no.calls.sends.length, 1);

  // A 500 after the write landed: the read shows it, so it is not a refusal.
  const lost = harness(provider({ onPriority: true }), { request: recurringRequest(), planId: 9, answer: { reached: true, status: 500, json: null } });
  const unknown = await F.run(lost.io);
  assert.equal(unknown.state, 'scheduled');
  assert.equal(lost.calls.sends.length, 1);

  // No answer and nothing changed: held for good, never re-sent, no follow-up by product.
  const p = provider({ onPriority: true });
  p.send = function (req) { this.state.writes.push(req); return { status: 0, json: null }; };
  const dead = harness(p, { request: recurringRequest(), planId: 9, answer: { reached: false } });
  const uncertain = await F.run(dead.io);
  assert.equal(uncertain.state, 'uncertain');
  assert.equal(dead.calls.sends.length, 1);
  assert.deepEqual(dead.calls.results.map((r) => r.outcome), ['verification_unknown']);
  assert.deepEqual(dead.calls.followUps, []);

  // A switch with no answer is followed up by its base product — the one thing it moves.
  const s = provider();
  s.send = function (req) { this.state.writes.push(req); return { status: 0, json: null }; };
  const sw = harness(s, { request: switchRequest(), planId: 7, answer: { reached: false } });
  assert.equal((await F.run(sw.io)).state, 'uncertain');
  assert.deepEqual(sw.calls.followUps.map((f) => f.proof.productId), [BASE]);
});

// ---- this cycle by the ONE rule (cycleOfPool), at the read's own time -------
//
// Reported 2026-11-11: an expired recurring block made verify() say
// verified while cycleOf called the same cycle empty. Both now ask one rule.

const withBlocks = (doc, mutate) => { const d = JSON.parse(JSON.stringify(doc)); mutate(d.content.dataBlocks); return d; };
const LATER = '2026-11-25T00:00:00.000Z'; // after this cycle's end (CYCLE_END, 21 Nov)

await check('verify: an expired recurring block proves nothing; the same blocks current at the read do', () => {
  const p = provider({ onPriority: true });
  const plan = D.evaluate(read(p, recurringRequest(), 9)).plan;
  p.send(D.buildRequest(plan));
  p.state.thisCycle = { ...p.state.reserved };
  // Healthy: the target renewing this cycle, read before it ends — final.
  assert.deepEqual(D.verify(plan, { serviceLine: p.serviceLine(), dataPool: p.dataPool(), observedAt: READ_AT }), { verified: true, scheduled: false, reason: null });
  // The SAME blocks read after they expired: no part of this cycle.
  assert.deepEqual(D.verify(plan, { serviceLine: p.serviceLine(), dataPool: p.dataPool(), observedAt: LATER }), { verified: false, reason: 'current_cycle_empty' });
  // An expired copy beside the current blocks is not counted twice: still final.
  const doubled = withBlocks(p.dataPool(), (blocks) => blocks.push({ ...blocks[0], expirationDate: '2026-10-21T00:00:00+00:00' }));
  assert.deepEqual(D.verify(plan, { serviceLine: p.serviceLine(), dataPool: doubled, observedAt: READ_AT }), { verified: true, scheduled: false, reason: null });
});

await check('verify: an unknown type, an undated block or a read with no time decides nothing', () => {
  const p = provider({ onPriority: true });
  const plan = D.evaluate(read(p, recurringRequest(), 9)).plan;
  p.send(D.buildRequest(plan));
  p.state.thisCycle = { ...p.state.reserved };
  const unknownType = withBlocks(p.dataPool(), (blocks) => blocks.push({ ...blocks[0], topUpProductId: B50, dataBlockType: 'Promotional' }));
  assert.deepEqual(D.verify(plan, { serviceLine: p.serviceLine(), dataPool: unknownType, observedAt: READ_AT }), { verified: false, reason: 'current_cycle_block_type_unknown' });
  const undated = withBlocks(p.dataPool(), (blocks) => { for (const b of blocks) delete b.expirationDate; });
  assert.deepEqual(D.verify(plan, { serviceLine: p.serviceLine(), dataPool: undated, observedAt: READ_AT }), { verified: false, reason: 'current_cycle_block_undated' });
  for (const at of [undefined, null, '', 'not a time']) {
    assert.deepEqual(D.verify(plan, { serviceLine: p.serviceLine(), dataPool: p.dataPool(), observedAt: at }), { verified: false, reason: 'current_cycle_read_time_unknown' }, String(at));
  }
  // Control: the same read, typed, dated and timed.
  assert.equal(D.verify(plan, { serviceLine: p.serviceLine(), dataPool: p.dataPool(), observedAt: READ_AT }).verified, true);
});

await check('evaluate: a previous cycle\'s block is never a pending change; an undecidable cycle refuses by its reason', () => {
  const p = provider({ onPriority: true });
  // Healthy, with an expired copy of the renewing block left beside it.
  const stale = read(p, recurringRequest(), 9);
  stale.dataPool = withBlocks(stale.dataPool, (blocks) => blocks.push({ ...blocks[0], expirationDate: '2026-10-21T00:00:00+00:00' }));
  assert.equal(D.evaluate(stale).ok, true, JSON.stringify(D.evaluate(stale).reasons));
  const unknownType = read(p, recurringRequest(), 9);
  unknownType.dataPool = withBlocks(unknownType.dataPool, (blocks) => { blocks[0].dataBlockType = 'Promotional'; });
  assert.deepEqual(D.evaluate(unknownType).reasons, ['current_cycle_block_type_unknown']);
  const untimed = { ...read(p, recurringRequest(), 9), observedAt: null };
  assert.deepEqual(D.evaluate(untimed).reasons, ['current_cycle_read_time_unknown']);
  // Read after this cycle ended: nothing renews in it — never "pending".
  assert.deepEqual(D.evaluate({ ...read(p, recurringRequest(), 9), observedAt: LATER }).reasons, ['current_cycle_empty']);
});

// ---- «add to current cycle» (designed 2026-11-10, never sendable) ----------
//
// Observed on a real line: 50 GB recurring → «add to current cycle» to 100 GB
// answered 200 isValid:true, left this cycle 50 GB RecurringPerBillingCycle +
// 50 GB OneTimePurchase of the SAME id, and reserved 2 × 50 GB for the next.

const currentCycleRequest = (target = [{ product_id: B50, count: 2 }, { product_id: B500, count: 0 }], current = [{ product_id: B50, count: 1 }]) => ({
  reference: 'REQ-3', revision: 1, current_plan_id: 11, target_plan_id: 12, current_plan_name: 'Local Priority - 50GB', target_plan_name: 'Local Priority - 100GB',
  automated_execution_enabled: true,
  commercial_selection: { plan_id: 12, plan_change_timing: 'immediate' },
  data_blocks: { kind: 'current_cycle', target, current },
});
const SENT_AT = '2026-11-11T09:00:00.000Z';
/** The pool after Starlink applied «add to current cycle» exactly as observed, or as `blocks` says. */
const poolAfter = (blocks, reserved = { [B50]: 2 }) => ({ content: {
  dataPoolId: POOL, productId: BASE, dataProductType: 'Land', usageLimit: 100 * 1e9, automaticTopUpEnabled: false,
  reservedDataBlocks: Object.entries(reserved).map(([id, n]) => ({ topUpProductId: id, reservedUnits: n, dataPerTopUp: id === B50 ? GB50 : GB500, dataUnitType: 'Bytes' })),
  dataBlocks: blocks,
} });
const recurring50 = { topUpProductId: B50, topUpCount: 1, dataBlockType: 'RecurringPerBillingCycle', startDate: '2026-11-05T00:00:00Z', expirationDate: CYCLE_END };
const oneTime50 = (start = '2026-11-11T09:00:02Z') => ({ topUpProductId: B50, topUpCount: 1, dataBlockType: 'OneTimePurchase', startDate: start, expirationDate: CYCLE_END });

await check('add to current cycle: an increase designs the observed PUT, every size with zeros, buys the difference, and is no door request', () => {
  const p = provider({ onPriority: true, reserved: { [B50]: 1 } });
  const e = D.evaluate(read(p, currentCycleRequest(), 11));
  assert.equal(e.ok, true, JSON.stringify(e.reasons));
  assert.equal(e.plan.kind, D.KIND.CURRENT_CYCLE);
  assert.equal(e.plan.timing, 'immediate');
  assert.deepEqual(e.plan.additions, { [B50]: 1 }, 'one 50 GB block bought now');
  assert.equal(e.plan.cycleEndsAt, CYCLE_END, 'the bought block lasts until this cycle ends');
  assert.equal(D.buildRequest(e.plan), null, 'never a request the POST door could carry');
  const req = D.currentCycleWrite(e.plan);
  assert.equal(req.method, 'PUT', 'never a POST');
  assert.equal(req.path, `/api/webagg/v1/public/subscriptions/line/${REF}/recurring-data`);
  assert.deepEqual(JSON.parse(req.body), { applyToCurrentMonth: true, recurringDataBlocks: [{ productId: B50, count: 2 }, { productId: B500, count: 0 }] });
});

await check('add to current cycle: a decrease, no change, or a change already pending is refused', () => {
  const down = provider({ onPriority: true, reserved: { [B50]: 2 } });
  assert.deepEqual(D.evaluate(read(down, currentCycleRequest([{ product_id: B50, count: 1 }], [{ product_id: B50, count: 2 }]), 11)).reasons, [D.REASONS.NOT_AN_INCREASE]);
  // Swapping 500 GB for 2 × 50 GB adds one size while removing another: not an increase.
  const swap = provider({ onPriority: true, reserved: { [B500]: 1 } });
  assert.deepEqual(D.evaluate(read(swap, currentCycleRequest([{ product_id: B50, count: 2 }, { product_id: B500, count: 0 }], [{ product_id: B500, count: 1 }]), 11)).reasons, [D.REASONS.NOT_AN_INCREASE]);
  const same = provider({ onPriority: true, reserved: { [B50]: 1 } });
  assert.deepEqual(D.evaluate(read(same, currentCycleRequest([{ product_id: B50, count: 1 }]), 11)).reasons, [D.REASONS.NOT_AN_INCREASE]);
  // Reserved already 2 while 1 renews: a change is in progress.
  const pending = provider({ onPriority: true, reserved: { [B50]: 2 }, thisCycle: { [B50]: 1 } });
  assert.deepEqual(D.evaluate(read(pending, currentCycleRequest([{ product_id: B50, count: 3 }], [{ product_id: B50, count: 2 }]), 11)).reasons, [D.REASONS.CHANGE_PENDING]);
  // Only an immediate request is this kind.
  const r = currentCycleRequest();
  r.commercial_selection.plan_change_timing = 'next_cycle';
  assert.equal(D.requestOf(r), null);
});

await check('add to current cycle is verified by its own trace, never by equal capacity', () => {
  const p = provider({ onPriority: true, reserved: { [B50]: 1 } });
  const plan = D.evaluate(read(p, currentCycleRequest(), 11)).plan;
  const verify = (blocks, reserved, sentAt = SENT_AT, observedAt = '2026-11-11T09:00:30.000Z') => D.verify(plan, { serviceLine: p.serviceLine(), dataPool: poolAfter(blocks, reserved), sentAt, observedAt });
  // The observed result: target reserved, the recurring block unchanged, the difference bought after the write.
  assert.deepEqual(verify([recurring50, oneTime50()]), { verified: true, scheduled: false, reason: null });
  // A one-off bought BEFORE the write is not this write's: equal capacity proves nothing.
  assert.equal(verify([recurring50, oneTime50('2026-11-10T12:00:00Z')]).reason, 'current_cycle_addition_unproven');
  // Only the next cycle reserved, nothing bought now: not what was asked.
  assert.equal(verify([recurring50]).reason, 'current_cycle_addition_unproven');
  // Reservation not moved.
  assert.equal(verify([recurring50, oneTime50()], { [B50]: 1 }).reason, 'not_changed');
  // A block of a type nobody has seen decides nothing.
  assert.equal(verify([recurring50, { ...oneTime50(), dataBlockType: 'Promotional' }]).reason, 'current_cycle_block_type_unknown');
  // No send time, no proof.
  assert.equal(verify([recurring50, oneTime50()], { [B50]: 2 }, null).reason, 'unreadable');
});

await check('add to current cycle, through the real flow: refused before Confirm, so nothing is claimed or sent', async () => {
  const p = provider({ onPriority: true, reserved: { [B50]: 1 } });
  const { io, calls } = harness(p, { request: currentCycleRequest(), planId: 11 });
  const outcome = await F.run(io);
  nothingSent(outcome, calls, 'refused_by_rules');
  assert.deepEqual(outcome.reasons, [D.REASONS.CURRENT_CYCLE_UNPROVEN]);
  // The employee is told why, in Arabic — and so for a decrease.
  const S = globalThis.EXT_STRINGS;
  assert.equal(F.failureMessage({ ...outcome, request: currentCycleRequest() }), S.ops_plan_change_refused_current_cycle_write_unproven);
  assert.equal(F.failureMessage({ state: 'refused_by_rules', reasons: [D.REASONS.NOT_AN_INCREASE], request: currentCycleRequest() }), S.ops_plan_change_refused_not_an_increase);
  assert.equal(calls.confirms.length, 0, 'nobody is asked to confirm a write that cannot be sent');
  assert.equal(calls.claims.length, 0, 'LEVANT is not asked to grant it');
});

// ---- 0.21.0: what a read must SHOW before an employee's own editor change is synced ----------

{
  const AT = '2026-11-11T10:00:00.000Z';
  const SENT = '2026-11-11T09:58:00.000Z';
  const line = (over = {}) => ({ content: { subscription: { subscriptionReferenceId: REF, dataPoolId: POOL, productId: BASE, active: true, ...over } } });
  const one = (id, count, type, start = '2026-10-21T00:00:00+00:00', end = CYCLE_END) => ({
    topUpProductId: id, topUpCount: count, totalDataAmount: count * GB50, dataUnitType: 'Bytes', dataBlockType: type, startDate: start, expirationDate: end,
  });
  const pool = (reserved, blocks) => ({ content: {
    dataPoolId: POOL, productId: BASE, dataProductType: 'Land', usageLimit: 100000000000,
    reservedDataBlocks: reserved.map(([id, n]) => ({ topUpProductId: id, reservedUnits: n, dataPerTopUp: GB50, dataUnitType: 'Bytes' })),
    dataBlocks: blocks,
  } });
  const proof = (over = {}) => ({ subscriptionReferenceId: REF, dataPoolId: null, currentCycle: true, sentAt: SENT,
    blocks: [{ productId: B50, count: 2 }, { productId: B500, count: 0 }], ...over });
  const shown = (p, dataPool, serviceLine = line(), observedAt = AT) => D.observedChangeShown(p, { serviceLine, dataPool, observedAt });
  const RENEWS = one(B50, 1, 'RecurringPerBillingCycle');
  const BOUGHT = one(B50, 1, 'OneTimePurchase', '2026-11-11T09:58:03+00:00');

  await check('21. the observed upgrade is shown only once the target is reserved AND the difference was bought after it', () => {
    assert.equal(shown(proof(), pool([[B50, 2], [B500, 0]], [RENEWS, BOUGHT])), true, 'the observed 2026-11-10 shape');
    assert.equal(shown(proof(), pool([[B50, 1]], [RENEWS])), false, 'nothing yet');
    assert.equal(shown(proof(), pool([[B50, 2]], [RENEWS])), false, 'reserved, one-off not yet there');
    // A one-off bought BEFORE it is what the line already held, never its
    // purchase. It used to keep this read waiting as "not its trace"; with
    // the target already held there is nothing left to buy, so the read is
    // final — and LEVANT's chain proof holds the line (the one-off has no
    // recorded upgrade behind it), saying so at once instead of two hours on.
    assert.equal(shown(proof(), pool([[B50, 2]], [RENEWS, one(B50, 1, 'OneTimePurchase', '2026-11-11T08:00:00+00:00')])), true, 'a one-off bought before it already holds the target');
    assert.equal(shown(proof({ blocks: [{ productId: B50, count: 3 }] }), pool([[B50, 3]], [RENEWS, one(B50, 1, 'OneTimePurchase', '2026-11-11T08:00:00+00:00')])), false,
      'a one-off bought before it counted as its own purchase');
    assert.equal(shown(proof(), pool([[B50, 2]], [RENEWS, BOUGHT, one(B500, 1, 'OneTimePurchase', '2026-11-11T09:59:00+00:00')])), false, 'more one-offs than it bought');
    assert.equal(shown(proof(), pool([[B50, 2]], [RENEWS, BOUGHT, one(B50, 1, 'OneTimePurchase', '2026-11-01T00:00:00+00:00')])), false, 'an earlier one-off beside the one it bought');
    assert.equal(shown(proof(), pool([[B50, 2]], [RENEWS, one(B50, 1, 'OneTimePurchase', '2026-11-11T09:58:03+00:00', '2026-11-11T09:59:00+00:00')])), false, 'its one-off expired at the read');
    // An expired one-off is no part of the cycle, on either count: beside the
    // one it bought, the change is still shown.
    assert.equal(shown(proof(), pool([[B50, 2]], [RENEWS, BOUGHT, one(B50, 1, 'OneTimePurchase', '2026-11-11T09:58:30+00:00', '2026-11-11T09:59:00+00:00')])), true, 'an expired one-off counted');
    // Everything else matches; one block of a type nobody knows decides nothing.
    assert.equal(shown(proof(), pool([[B50, 2]], [RENEWS, BOUGHT, { ...BOUGHT, topUpProductId: B500, dataBlockType: 'Mystery' }])), false, 'a cycle the rule cannot judge');
    assert.equal(shown(proof({ sentAt: 'nope' }), pool([[B50, 2]], [RENEWS, BOUGHT])), false, 'no operation time');
  });

  await check('22. for the next cycle, or with nothing to buy now, the reservation is all a read can show', () => {
    assert.equal(shown(proof({ currentCycle: false }), pool([[B50, 2]], [RENEWS])), true, 'a monthly change');
    assert.equal(shown(proof({ currentCycle: null }), pool([[B50, 2]], [RENEWS])), true, 'a flag nobody read');
    assert.equal(shown(proof({ currentCycle: false }), pool([[B50, 2]], [RENEWS, { ...RENEWS, dataBlockType: 'Mystery' }])), true, 'the cycle is not asked');
    assert.equal(shown(proof({ blocks: [{ productId: B50, count: 1 }] }), pool([[B50, 1]], [RENEWS])), true, 'no difference');
    assert.equal(shown(proof({ blocks: [{ productId: B50, count: 1 }] }), pool([[B50, 1]], [one(B50, 2, 'RecurringPerBillingCycle')])), true, 'a reduction');
  });

  await check('23. another line, subscription or pool shows nothing, and neither does an unreadable pool', () => {
    const ok = pool([[B50, 2]], [RENEWS, BOUGHT]);
    assert.equal(shown(proof(), ok, line({ subscriptionReferenceId: '00000000-0000-4000-8000-000000000000' })), false);
    assert.equal(shown(proof({ subscriptionReferenceId: null, dataPoolId: 'DP-other-pool-01' }), ok), false);
    assert.equal(shown(proof(), ok, line({ dataPoolId: null })), false);
    assert.equal(shown(proof(), { content: { ...ok.content, dataPoolId: 'DP-other-pool-01' } }), false);
    assert.equal(shown(proof(), { content: { ...ok.content, reservedDataBlocks: 'x' } }), false);
    assert.equal(shown(proof(), null), false);
    assert.equal(shown(null, ok), false);
  });

  await check('24. the one-off is the operation\'s own: started at its moment, never a purchase made after it (2026-11-11 review)', () => {
    const at = (iso) => pool([[B50, 2]], [RENEWS, one(B50, 1, 'OneTimePurchase', iso)]);
    // A separate 50 GB one-off bought the next day, beside a reservation of
    // two: the shape of an upgrade, but not this operation's effect.
    assert.equal(shown(proof(), at('2026-11-12T09:00:00+00:00'), line(), '2026-11-12T09:30:00.000Z'), false, 'a later, separate purchase');
    assert.equal(shown(proof(), at('2026-11-11T10:04:00+00:00')), false, 'started past the clocks\' skew after it');
    // The two clocks may disagree by five minutes either way.
    assert.equal(shown(proof(), at('2026-11-11T10:02:30+00:00')), true, 'within the skew after it');
    assert.equal(shown(proof(), at('2026-11-11T09:54:00+00:00')), true, 'within the skew before it');
    // Past the skew before it, a one-off is an earlier purchase: what the
    // line held, so its own is still awaited when the target asks for more.
    const for150 = (iso) => pool([[B50, 3]], [RENEWS, one(B50, 1, 'OneTimePurchase', '2026-11-11T09:00:00+00:00'), one(B50, 1, 'OneTimePurchase', iso)]);
    const to150 = proof({ blocks: [{ productId: B50, count: 3 }] });
    assert.equal(shown(to150, for150('2026-11-11T09:54:00+00:00')), true, 'within the skew before it: its own');
    assert.equal(shown(to150, pool([[B50, 3]], [RENEWS, one(B50, 1, 'OneTimePurchase', '2026-11-11T09:00:00+00:00'), one(B50, 1, 'OneTimePurchase', '2026-11-11T09:52:30+00:00')])), true,
      'past the skew before it: an earlier purchase — the target already held, nothing left to buy');
    assert.equal(shown(to150, pool([[B50, 3]], [RENEWS, one(B50, 1, 'OneTimePurchase', '2026-11-11T09:52:30+00:00')])), false, 'past the skew before it: earlier, its own still awaited');
    // A read taken hours later still shows the operation's own purchase.
    assert.equal(shown(proof(), pool([[B50, 2]], [RENEWS, BOUGHT]), line(), '2026-11-11T11:55:00.000Z'), true, 'a delayed read');
  });

  await check('25. a second upgrade in one cycle (100→150 after 50→100) waits for ITS OWN one-off, not for the first one\'s again (second 2026-11-11 review)', () => {
    const to150 = proof({ blocks: [{ productId: B50, count: 3 }, { productId: B500, count: 0 }] });
    const FIRST = one(B50, 1, 'OneTimePurchase', '2026-11-11T09:30:01+00:00');
    // Before Starlink shows it: the reservation and the first upgrade's one-off only.
    assert.equal(shown(to150, pool([[B50, 2]], [RENEWS, FIRST])), false, 'the reservation not moved yet');
    assert.equal(shown(to150, pool([[B50, 3], [B500, 0]], [RENEWS, FIRST])), false, 'reserved, its own one-off not there yet');
    // Shown: what renews, the first one-off, and its own 50 GB at its moment.
    assert.equal(shown(to150, pool([[B50, 3], [B500, 0]], [RENEWS, FIRST, BOUGHT])), true, 'the second upgrade shown');
    // It raised 50 GB over what the line held: 100 GB more is not its trace.
    assert.equal(shown(to150, pool([[B50, 3]], [RENEWS, FIRST, one(B50, 2, 'OneTimePurchase', '2026-11-11T09:58:03+00:00')])), false, 'more than it raised');
    // A purchase after it shows nothing of it.
    assert.equal(shown(to150, pool([[B50, 3]], [RENEWS, FIRST, one(B50, 1, 'OneTimePurchase', '2026-11-11T09:59:30+00:00'), one(B50, 1, 'OneTimePurchase', '2026-11-11T10:20:00+00:00')]), line(), '2026-11-11T10:30:00.000Z'), true,
      'its own is there; a later purchase beside it is LEVANT\'s to judge');
    assert.equal(shown(to150, pool([[B50, 3]], [RENEWS, FIRST, one(B50, 1, 'OneTimePurchase', '2026-11-11T10:20:00+00:00')]), line(), '2026-11-11T10:30:00.000Z'), false,
      'only a purchase after it');
    // A one-off whose start nobody can read cannot be placed: nothing is shown.
    assert.equal(shown(to150, pool([[B50, 3]], [RENEWS, FIRST, { ...BOUGHT, startDate: 'whenever' }])), false, 'an unreadable start');
    // ...not even beside its own purchase: an extra one-off nobody can place
    // is not skipped.
    assert.equal(shown(proof(), pool([[B50, 2]], [RENEWS, BOUGHT, { ...BOUGHT, startDate: 'whenever' }])), false, 'an unplaceable one-off beside its own');
  });
}

if (failures.length > 0) {
  console.error(`\n${failures.length} data-block case(s) failed`);
  process.exit(1);
}
console.log(`\n${passed} cases passed`);
