/*
 * The reactivation SEQUENCE, executed with fakes — the final pre-write gate
 * above all.
 *
 * `ops-reactivation.mjs` proves the rules on one read. This proves the order:
 * that the write is never made on the read the dialog was built from, that a
 * line which changed while the dialog was open gets NO write, that a changed
 * figure gets a new confirmation and no write until it has one, and that an
 * unchanged line at unchanged figures gets exactly ONE write.
 *
 * `send` is the only way the flow can reach Starlink's update endpoint, so the
 * number of calls to it IS the number of provider writes.
 *
 * Called by `UnifiedExtensionPackageTest`, which fails if this exits non-zero.
 *
 * argv: <path to the extension directory>
 */

import { strict as assert } from 'node:assert';
import { pathToFileURL } from 'node:url';
import path from 'node:path';

const dir = process.argv[2];
for (const file of ['strings.js', 'ops/line-state.js', 'ops/reactivation.js', 'ops/operation-events.js', 'ops/reactivation-flow.js']) {
  await import(pathToFileURL(path.join(dir, file)).href);
}

const X = globalThis.OPS_REACTIVATION;
const F = globalThis.OPS_REACTIVATION_FLOW;
const S = globalThis.EXT_STRINGS;
assert.ok(F, 'reactivation-flow.js did not publish OPS_REACTIVATION_FLOW');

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

// ---- fixtures: the two captured lines ----------------------------------------------------

const SL = 'SL-DF-9862000-72';
const ACC = 'ACC-DF-1111000-46';
const REF = 'afd84301-5c2e-4f7a-9d1b-2a6c0e9f4b11';
const OTHER_REF = 'bbbbbbbb-5c2e-4f7a-9d1b-2a6c0e9f4b11';
const UNLIMITED = 'cy-consumer-subscription-mini-mobile-regional-increased-0526';
const ROAM_100 = 'cy-consumer-subscription-roam-100-0526';
const NOW = Date.parse('2026-09-27T11:30:00Z');

const subscription = (overrides = {}) => ({
  subscriptionReferenceId: REF, productId: UNLIMITED, productDescription: 'التجوال - غير محدود',
  delayedProductId: null, delayedDataPoolId: null, dataPoolId: null, consumeFromPool: false,
  endDate: '2026-09-26T00:00:00', active: false, canChangeService: true, canResumeService: false,
  pendingActivation: false, isPaused: false, isSuspended: false, isStandby: false, isStandbyPending: false,
  ...overrides,
});
const standbySub = (overrides = {}) => subscription({
  productId: 'cy-standby-mode', productDescription: 'وضع الاستعداد', active: true, endDate: null,
  isStandby: true, isStandbyPending: false, consumeFromPool: true, ...overrides,
});
const serviceLine = (sub) => ({ content: { accountReferenceId: ACC, subscription: sub, userTerminals: [] } });

const recurring = (monthly) => [{ effectiveTimestamp: '2026-10-26T00:00:00+00:00', amount: monthly, isoCurrencyCode: 'EUR', productType: 0, transactionType: 0 }];
const option = (productId, variants) => ({ productResponse: { productId }, variants });

// The ended line: one plain variant, nothing due now.
const endedOptions = () => ({ content: {
  currentProduct: { productId: UNLIMITED, isoCurrencyCode: 'EUR', isStandby: false, deprecatedInFavorOfProductReferenceId: null },
  pendingProduct: null,
  changeOptions: [option(UNLIMITED, [{ effectiveTimestamp: null, immediateCharges: [], recurringCharges: recurring(95), oneTimeAmount: 0, recurringAmount: 95, dataBlocks: [] }])],
} });

// Standby: two variants per plan, «from now» with a charge and a credit.
const twoVariants = (monthly, charge, credit) => [
  { effectiveTimestamp: '2026-10-26T00:00:00+00:00', immediateCharges: [], recurringCharges: recurring(monthly), oneTimeAmount: 0, recurringAmount: monthly, dataBlocks: [] },
  {
    effectiveTimestamp: null, recurringCharges: recurring(monthly), recurringAmount: monthly, dataBlocks: [],
    immediateCharges: [
      { amount: charge, isoCurrencyCode: 'EUR', transactionType: 0 },
      { amount: -credit, isoCurrencyCode: 'EUR', transactionType: 2 },
    ],
    oneTimeAmount: Math.round((charge - credit) * 100) / 100,
  },
];
const standbyOptions = (unlimited = twoVariants(95, 84.54, 25.36), withUnlimited = true) => ({ content: {
  currentProduct: { productId: 'cy-standby-mode', isoCurrencyCode: 'EUR', isStandby: true, deprecatedInFavorOfProductReferenceId: null },
  pendingProduct: null,
  changeOptions: [
    option(ROAM_100, twoVariants(45, 37.11, 11.13)),
    ...(withUnlimited ? [option(UNLIMITED, unlimited)] : []),
  ],
} });

const surcharge = (value = 0) => ({ content: { price: { value, currencyCode: { isoString: 'USD' } } }, errors: [], isValid: true });

const state = ({ sub = subscription(), options = endedOptions(), demand = surcharge(), line } = {}) => ({
  serviceLine: line || serviceLine(sub),
  changeOptions: options,
  demandSurcharge: demand,
  paymentMethod: { content: { type: 'card' } },
  paymentMethodFailed: false,
});
const ended = (o = {}) => state(o);
const standby = (o = {}) => state({ sub: standbySub(), options: standbyOptions(), ...o });

const ACCEPTED = { reached: true, status: 200, json: { errors: [], warnings: [], information: [], isValid: true } };

/**
 * A run with fakes. `reads` is the sequence of Starlink states the flow will
 * read, in order; `answers` the employee's answers to each dialog.
 */
/** LEVANT's answer for the page: the recorded package and the offered products' packages. */
const LEVANT_UNLIMITED = {
  stored: 'unlimited', visible: true, sameDevice: true,
  // The server's answer per product (0.10.8): the package and how it knows it.
  offered: { [ROAM_100]: { package: '100gb', source: 'known_product_id' }, [UNLIMITED]: { package: 'unlimited', source: 'known_product_id' } },
};

function harness({ reads, answers = [pickUnlimited], sent = ACCEPTED, verified = true, recent = [], pageLine = () => SL, clock = null, levant = [LEVANT_UNLIMITED] }) {
  const calls = { reads: 0, levant: 0, levantAtSend: null, confirms: [], sends: [], readsAtSend: null, reports: [], guard: [], correlations: [], syncs: [], followUps: [] };
  // A clock that moves: minutes in the dialog, seconds for Starlink to answer.
  let time = NOW;
  const tick = (ms) => { if (clock) time += ms; };
  const io = {
    serviceLineId: SL,
    currentServiceLineId: pageLine,
    recentlyReactivated: async () => (recent.length ? recent.shift() : false),
    setGuard: async (on) => { calls.guard.push(on); },
    readState: async () => {
      const next = reads[Math.min(calls.reads, reads.length - 1)];
      calls.reads++;
      if (next instanceof Error) throw next;
      return structuredClone(next);
    },
    levantPackages: async () => {
      const next = levant[Math.min(calls.levant, levant.length - 1)];
      calls.levant++;
      return next === null ? null : structuredClone(next);
    },
    now: () => time,
    confirm: async (arg) => {
      tick(5 * 60 * 1000);
      calls.confirms.push(arg);
      const answer = answers.length ? answers.shift() : null;
      return typeof answer === 'function' ? answer(arg) : answer;
    },
    recordContext: async () => ({ serviceLineId: SL }),
    send: async (request) => {
      calls.sends.push(request);
      calls.readsAtSend = calls.reads;
      calls.levantAtSend = calls.levant;
      tick(2000);
      calls.answeredAt = time;
      return sent;
    },
    verify: async () => {
      // The real read-back waits 1.5 s, 3 s, then more: nine seconds here.
      tick(9 * 1000);
      return verified ? { verified: true, reason: null } : { verified: false, reason: 'not_active' };
    },
    report: async (event) => { calls.reports.push(event); calls.reportedAt = time; return { ok: true }; },
    rememberCorrelation: async (id) => { calls.correlations.push(id); },
    sync: async (id) => { calls.syncs.push(id); return { answered: true, view: { ok: true, text: 'ok' } }; },
    followUp: async (id, proof) => { calls.followUps.push({ id, proof }); return { answered: false, queued: true, view: { ok: true, text: 'queued' } }; },
    newId: () => 'c0ffee00-0000-4000-8000-000000000001',
    progress: () => {},
  };
  return { io, calls };
}

function pickUnlimited({ choices }) {
  return choices.find((c) => c.productId === UNLIMITED) || null;
}

const PROVEN = { path: `/api/webagg/v1/public/subscriptions/line/${REF}/product/${UNLIMITED}/update?schedule=false`, body: '{}' };

const noWrite = (outcome, calls, stateName) => {
  assert.equal(calls.sends.length, 0, 'a provider write was sent');
  assert.deepEqual(calls.guard, [], 'the write guard was taken for a write that never happened');
  assert.equal(calls.reports.length, 0, 'an operation was recorded for a write that never happened');
  assert.equal(outcome.state, stateName);
};

// ---- 0. a Standby line comes back on LEVANT's package, asked twice ------------------------

await check('Standby: one choice — LEVANT\'s package — shown with what it was; LEVANT asked again after Confirm; ONE POST', async () => {
  const { io, calls } = harness({ reads: [standby(), standby()] });
  const outcome = await F.run(io);
  assert.equal(outcome.state, 'verified');
  assert.equal(calls.confirms.length, 1);
  assert.deepEqual(calls.confirms[0].choices.map((c) => [c.productId, c.package]), [[UNLIMITED, 'unlimited']]);
  assert.equal(calls.confirms[0].storedPackage, 'unlimited');
  assert.equal(calls.levantAtSend, 2, 'the target was not decided again on the read after Confirm');
  assert.deepEqual(calls.sends, [PROVEN]);
});

await check('Standby with 100 GB recorded: the dialog offers 100 GB, and nothing else', async () => {
  const hundred = { ...LEVANT_UNLIMITED, stored: '100gb' };
  const { io, calls } = harness({ reads: [standby(), standby()], levant: [hundred], answers: [({ choices }) => choices[0]] });
  await F.run(io);
  assert.deepEqual(calls.confirms[0].choices.map((c) => c.productId), [ROAM_100]);
  assert.ok(calls.sends[0].path.includes(ROAM_100));
});

await check('LEVANT unreachable, or no recorded package: refused before any dialog, no POST', async () => {
  for (const [answer, reason] of [
    [null, X.REASONS.LEVANT_PLAN_UNAVAILABLE],
    [{ ...LEVANT_UNLIMITED, stored: null }, X.REASONS.STORED_PACKAGE_UNKNOWN],
    [{ ...LEVANT_UNLIMITED, sameDevice: false }, X.REASONS.DEVICE_NOT_RECORDED],
    [{ unmatched: true }, X.REASONS.LEVANT_ACCOUNT_UNMATCHED],
    // LEVANT recognises the recorded package's product only from Starlink's words (0.10.8).
    [{ ...LEVANT_UNLIMITED, offered: { ...LEVANT_UNLIMITED.offered, [UNLIMITED]: { package: 'unlimited', source: 'description' } } }, X.REASONS.PROVIDER_PRODUCT_NOT_TRUSTED],
  ]) {
    const { io, calls } = harness({ reads: [standby()], levant: [answer] });
    const outcome = await F.run(io);
    noWrite(outcome, calls, 'refused_by_rules');
    assert.equal(calls.confirms.length, 0, 'a dialog was opened');
    assert.deepEqual(outcome.reasons, [reason]);
    assert.equal(F.failureMessage(outcome), S['ops_reactivate_refused_' + reason]);
  }
});

await check('5. the target named by id before Confirm and only by its words after: no POST, said as LEVANT\'s', async () => {
  const words = { ...LEVANT_UNLIMITED, offered: { ...LEVANT_UNLIMITED.offered, [UNLIMITED]: { package: 'unlimited', source: 'description' } } };
  const { io, calls } = harness({ reads: [standby(), standby()], levant: [LEVANT_UNLIMITED, words] });
  const outcome = await F.run(io);
  noWrite(outcome, calls, 'state_changed');
  assert.deepEqual(outcome.reasons, [X.REASONS.PROVIDER_PRODUCT_NOT_TRUSTED]);
  assert.equal(F.failureMessage(outcome), 'تم التعرف على الباقة، لكن إصدار Starlink هذا لم يُعتمد بعد للتنفيذ من LEVANT. لم يُرسل أي طلب.');
  // The control: a reason about the line keeps «تغيّر الخط…».
  assert.ok(F.failureMessage({ state: 'state_changed', reasons: [X.REASONS.PAUSED] }).startsWith(S.ops_reactivate_state_changed));
});

await check('LEVANT\'s package moved between Confirm and the fresh read: no POST', async () => {
  const moved = { ...LEVANT_UNLIMITED, stored: '100gb' };
  const { io, calls } = harness({ reads: [standby(), standby()], levant: [LEVANT_UNLIMITED, moved] });
  const outcome = await F.run(io);
  noWrite(outcome, calls, 'state_changed');
  assert.deepEqual(outcome.reasons, [X.REASONS.TARGET_WITHDRAWN]);
});

await check('a billing suspension: refused before any dialog, in its own words, on both paths', async () => {
  for (const read of [standby(), ended()]) {
    const { io, calls } = harness({ reads: [{ ...read, billingSuspended: true }] });
    const outcome = await F.run(io);
    noWrite(outcome, calls, 'refused_by_rules');
    assert.equal(outcome.reasons[0], X.REASONS.BILLING_SUSPENDED);
    assert.equal(F.failureMessage(outcome), 'لا يمكن إعادة التفعيل قبل معالجة مشكلة الفوترة.');
  }
});

// ---- 1. the state moved while the dialog was open: NO write ------------------------------

await check('ended line → confirm → fresh state active: no POST', async () => {
  const { io, calls } = harness({ reads: [ended(), ended({ sub: subscription({ active: true, endDate: null }) })] });
  const outcome = await F.run(io);
  noWrite(outcome, calls, 'state_changed');
  assert.ok(outcome.reasons.includes(X.REASONS.ALREADY_ACTIVE));
  assert.equal(calls.reads, 2, 'the gate did not read again');
});

await check('Standby → confirm Unlimited → no longer Standby: no POST', async () => {
  const left = standby({ sub: standbySub({ productId: UNLIMITED, isStandby: false }) });
  const { io, calls } = harness({ reads: [standby(), left] });
  const outcome = await F.run(io);
  noWrite(outcome, calls, 'state_changed');
  assert.deepEqual(outcome.reasons, [X.REASONS.PATH_CHANGED]);
});

await check('Standby → confirm Unlimited → Unlimited withdrawn: no POST, and never 100 GB instead', async () => {
  const { io, calls } = harness({ reads: [standby(), standby({ options: standbyOptions(undefined, false) })] });
  const outcome = await F.run(io);
  noWrite(outcome, calls, 'state_changed');
  assert.deepEqual(outcome.reasons, [X.REASONS.PACKAGE_NOT_OFFERED]);
});

await check('Standby → confirm Unlimited → subscription reference changed: no POST', async () => {
  const { io, calls } = harness({ reads: [standby(), standby({ sub: standbySub({ subscriptionReferenceId: OTHER_REF }) })] });
  const outcome = await F.run(io);
  noWrite(outcome, calls, 'state_changed');
  assert.deepEqual(outcome.reasons, [X.REASONS.REFERENCE_CHANGED]);
});

await check('a pending change or a suspension that appeared: no POST', async () => {
  const pending = standbyOptions();
  pending.content.pendingProduct = { productId: ROAM_100 };
  const one = harness({ reads: [standby(), standby({ options: pending })] });
  noWrite(await F.run(one.io), one.calls, 'state_changed');

  const two = harness({ reads: [ended(), ended({ sub: subscription({ isSuspended: true }) })] });
  noWrite(await F.run(two.io), two.calls, 'state_changed');
});

await check('the page moved to another line: no POST, and nothing read for it', async () => {
  const { io, calls } = harness({ reads: [ended()], pageLine: () => 'SL-DF-1234567-89' });
  const outcome = await F.run(io);
  noWrite(outcome, calls, 'state_changed');
  assert.deepEqual(outcome.reasons, [X.REASONS.SERVICE_LINE_CHANGED]);
  assert.equal(calls.reads, 1);
});

await check('the fresh read failed: no POST', async () => {
  const { io, calls } = harness({ reads: [ended(), new Error('network')] });
  noWrite(await F.run(io), calls, 'reread_failed');
});

await check('another tab reactivated the line while this one asked: no POST', async () => {
  const { io, calls } = harness({ reads: [ended(), ended()], recent: [false, true] });
  noWrite(await F.run(io), calls, 'recent');
});

// ---- 2. the figures moved: NO write without a new confirmation ----------------------------

await check('59.18 confirmed, 58.54 now: no POST, and a new confirmation on the new figures', async () => {
  const later = standby({ options: standbyOptions(twoVariants(95, 83.90, 25.36)) });
  const { io, calls } = harness({ reads: [standby(), later], answers: [pickUnlimited, null] });
  const outcome = await F.run(io);
  noWrite(outcome, calls, 'cancelled');
  assert.equal(calls.confirms.length, 2);
  const again = calls.confirms[1];
  assert.equal(again.changed.previous.dueNow.amount, 59.18);
  assert.deepEqual(again.changed.fields, ['due_now_amount', 'charges']);
  assert.equal(again.choices.length, 1);
  assert.equal(again.choices[0].productId, UNLIMITED);
  assert.equal(again.choices[0].dueNow.amount, 58.54);
});

await check('a surcharge that appeared: no POST without a new confirmation', async () => {
  const { io, calls } = harness({ reads: [ended(), ended({ demand: surcharge(5) })], answers: [pickUnlimited, null] });
  const outcome = await F.run(io);
  noWrite(outcome, calls, 'cancelled');
  assert.deepEqual(calls.confirms[1].changed.fields, ['surcharge_amount', 'payment_required']);
});

await check('re-confirmed on the new figures and unchanged since: exactly ONE POST, at the new price', async () => {
  const later = standby({ options: standbyOptions(twoVariants(95, 83.90, 25.36)) });
  const { io, calls } = harness({ reads: [standby(), later, later], answers: [pickUnlimited, pickUnlimited] });
  const outcome = await F.run(io);
  assert.equal(outcome.state, 'verified');
  assert.equal(calls.sends.length, 1);
  assert.deepEqual(calls.sends[0], PROVEN);
  assert.equal(calls.readsAtSend, 3, 'the re-confirmation was not itself re-checked');
});

await check('re-confirmed, then the line changed: no POST', async () => {
  const later = standby({ options: standbyOptions(twoVariants(95, 83.90, 25.36)) });
  const gone = standby({ sub: standbySub({ isStandbyPending: true }) });
  const { io, calls } = harness({ reads: [standby(), later, gone], answers: [pickUnlimited, pickUnlimited] });
  noWrite(await F.run(io), calls, 'state_changed');
});

await check('figures that move after every confirmation stop after three: no POST', async () => {
  const prices = [84.54, 83.9, 83.2, 82.5, 81.8].map((c) => standby({ options: standbyOptions(twoVariants(95, c, 25.36)) }));
  const { io, calls } = harness({ reads: prices, answers: [pickUnlimited, pickUnlimited, pickUnlimited, pickUnlimited] });
  noWrite(await F.run(io), calls, 'price_unstable');
  assert.equal(calls.confirms.length, F.MAX_CONFIRMATIONS);
});

// ---- 3. unchanged: exactly one write ---------------------------------------------------

await check('Standby unchanged at unchanged figures: exactly ONE POST, after the fresh read', async () => {
  const { io, calls } = harness({ reads: [standby(), standby()] });
  const outcome = await F.run(io);
  assert.equal(outcome.state, 'verified');
  assert.equal(calls.sends.length, 1);
  assert.deepEqual(calls.sends[0], PROVEN);
  assert.equal(calls.readsAtSend, 2, 'the write was made on the dialog\'s own read');
  assert.equal(calls.confirms.length, 1);
  assert.deepEqual(calls.guard, [true]);
  assert.equal(calls.reports.length, 1);
  assert.equal(calls.reports[0].result, 'success');
  assert.equal(calls.reports[0].details.reactivation_path, 'standby');
  assert.deepEqual(calls.syncs, ['c0ffee00-0000-4000-8000-000000000001']);
});

await check('ended line unchanged: exactly ONE POST, on its own product', async () => {
  const { io, calls } = harness({ reads: [ended(), ended()] });
  assert.equal((await F.run(io)).state, 'verified');
  assert.equal(calls.sends.length, 1);
  assert.deepEqual(calls.sends[0], PROVEN);
  assert.equal(calls.reports[0].details.reactivation_path, 'ended_line');
});

await check('the live ended line with consumeFromPool and no pool (0.8.1): exactly ONE POST, the proven one', async () => {
  const live = ended({ sub: subscription({ consumeFromPool: true, dataPoolId: null, delayedDataPoolId: null }) });
  const { io, calls } = harness({ reads: [live, live] });
  assert.equal((await F.run(io)).state, 'verified');
  assert.equal(calls.sends.length, 1);
  assert.deepEqual(calls.sends[0], PROVEN);
});

await check('cancelled at the first dialog: no second read, no POST', async () => {
  const { io, calls } = harness({ reads: [ended()], answers: [null] });
  noWrite(await F.run(io), calls, 'cancelled');
  assert.equal(calls.reads, 1);
});

// ---- 4. after the one write: never another ------------------------------------------------

await check('Starlink refused: one POST, the guard lifted, a failure recorded', async () => {
  const { io, calls } = harness({ reads: [ended(), ended()], sent: { reached: true, status: 400, json: { isValid: false, errors: [{ errorCode: 'NOPE' }] } } });
  assert.equal((await F.run(io)).state, 'refused');
  assert.equal(calls.sends.length, 1);
  assert.deepEqual(calls.guard, [true, false]);
  assert.equal(calls.reports[0].result, 'failure');
});

// Until 0.8.2 this ended with NO sync at all and the employee was told to
// press «مزامنة LEVANT» once Starlink caught up — the real reactivation of
// 2026-09-28 left LEVANT wrong until somebody did. Still one POST and no
// immediate sync; now a follow-up is KEPT that re-reads the line and syncs
// only once it proves the write landed (post-operation-sync.js).
await check('an answer lost and a read-back unconfirmed: one POST, never a second, no sync now — a proof-gated follow-up', async () => {
  const { io, calls } = harness({ reads: [ended(), ended()], sent: { reached: false, status: null, json: null }, verified: false });
  const outcome = await F.run(io);
  assert.equal(outcome.state, 'uncertain');
  assert.equal(calls.sends.length, 1);
  assert.deepEqual(calls.guard, [true]);
  assert.equal(calls.reports[0].result, 'verification_unknown');
  assert.deepEqual(calls.correlations, ['c0ffee00-0000-4000-8000-000000000001']);
  assert.deepEqual(calls.syncs, [], 'synced before Starlink showed the write');
  assert.deepEqual(calls.followUps, [{ id: 'c0ffee00-0000-4000-8000-000000000001', proof: { subscriptionReferenceId: REF, productId: UNLIMITED, fromStandby: false } }]);
  assert.equal(outcome.followUp.queued, true);
});

await check('a verified reactivation syncs at once and keeps no follow-up; a refusal asks for neither', async () => {
  const ok = harness({ reads: [ended(), ended()] });
  await F.run(ok.io);
  assert.equal(ok.calls.syncs.length, 1);
  assert.deepEqual(ok.calls.followUps, []);
  const no = harness({ reads: [ended(), ended()], sent: { reached: true, status: 400, json: { isValid: false, errors: [] } } });
  await F.run(no.io);
  assert.deepEqual(no.calls.syncs, []);
  assert.deepEqual(no.calls.followUps, []);
});

// ---- 5. when it happened -------------------------------------------------------------------

await check('Starlink answers at T0, the read-back ends at T0 + 9 s: the event says T0', async () => {
  const { io, calls } = harness({ reads: [standby(), standby()], clock: true });
  assert.equal((await F.run(io)).state, 'verified');
  const t0 = calls.answeredAt;
  assert.equal(calls.reportedAt, t0 + 9000, 'the harness did not wait out the read-back');
  assert.equal(calls.reports.length, 1);
  assert.equal(calls.reports[0].occurredAt, new Date(t0).toISOString());
  assert.notEqual(calls.reports[0].occurredAt, new Date(t0 + 9000).toISOString(), 'stamped after verification');
  assert.notEqual(calls.reports[0].occurredAt, new Date(NOW).toISOString(), 'stamped when the dialog opened');
});

await check('a refusal is stamped when Starlink refused', async () => {
  const refused = harness({ reads: [ended(), ended()], clock: true, sent: { reached: true, status: 400, json: { isValid: false, errors: [] } } });
  assert.equal((await F.run(refused.io)).state, 'refused');
  assert.equal(refused.calls.reports[0].occurredAt, new Date(refused.calls.answeredAt).toISOString());
});

await check('a lost answer is stamped when the uncertainty became known, and kept through the read-back', async () => {
  const lost = harness({ reads: [ended(), ended()], clock: true, sent: { reached: false, status: null, json: null }, verified: false });
  assert.equal((await F.run(lost.io)).state, 'uncertain');
  assert.equal(lost.calls.sends.length, 1, 'the provider write was retried');
  assert.equal(lost.calls.reportedAt, lost.calls.answeredAt + 9000);
  assert.equal(lost.calls.reports[0].result, 'verification_unknown');
  assert.equal(lost.calls.reports[0].occurredAt, new Date(lost.calls.answeredAt).toISOString());
});

// ---- 6. every stop has a sentence ----------------------------------------------------------

await check('every outcome that stops before the write has an Arabic sentence', async () => {
  for (const stop of ['no_service_line', 'recent', 'read_failed', 'use_standby', 'reread_failed', 'price_unstable']) {
    assert.equal(typeof F.failureMessage({ state: stop }), 'string', stop);
  }
  const changed = F.failureMessage({ state: 'state_changed', reasons: [X.REASONS.TARGET_WITHDRAWN] });
  assert.ok(changed.startsWith(S.ops_reactivate_state_changed));
  assert.ok(changed.includes(S.ops_reactivate_refused_target_withdrawn));
  for (const rendered of ['cancelled', 'verified', 'unverified', 'uncertain', 'mfa', 'refused']) {
    assert.equal(F.failureMessage({ state: rendered }), null, rendered);
  }
});

if (failures.length > 0) {
  console.error(`\n${failures.length} reactivation-flow case(s) failed`);
  process.exit(1);
}

console.log(`\n${passed} cases passed`);
