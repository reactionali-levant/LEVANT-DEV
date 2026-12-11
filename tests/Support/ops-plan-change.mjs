/*
 * «تغيير الباقة» — the rules on one read, and the SEQUENCE around the one
 * write, executed with fakes.
 *
 * Fixtures are shaped like the change captured on 2026-10-03 (M501, Roam
 * 100 GB → Unlimited, «Now»): an active line on the 100 GB product, change
 * options offering Unlimited with two variants — «from now» with a charge,
 * and the next cycle with nothing due — beside products LEVANT does not
 * sell (Residential, Standby).
 *
 * Pinned: the request decides the direction and the line must still be on
 * the package it was filed for; which package a product IS is LEVANT's
 * answer for the read (`provider_plan` / `offered_plans`, played here by
 * `SERVER`), never a table in the extension, so a `gr-` catalogue account
 * behaves exactly like a `cy-` one; only
 * the «from now» variant, exactly one target; LEVANT's request is asked
 * before the first read and again before the write; the write is never made
 * on the dialog's read; a moved figure is a new confirmation and a moved
 * state is a stop; exactly one POST, at the captured path with `{}`; a lost
 * or unconfirmed answer is never re-sent and is not a success; the sync runs
 * only after a verified read-back and the event; the Intake request is never
 * touched.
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
// data-block-change.js loads as the manifest loads it, so every request here
// is also proven NOT to take the Priority branch (0.17.0).
for (const file of ['strings.js', 'ops/line-state.js', 'ops/reactivation.js', 'ops/operation-events.js', 'ops/plan-change.js', 'ops/data-block-change.js', 'ops/plan-change-flow.js']) {
  await import(pathToFileURL(path.join(dir, file)).href);
}

const P = globalThis.OPS_PLAN_CHANGE;
const F = globalThis.OPS_PLAN_CHANGE_FLOW;
const X = globalThis.OPS_REACTIVATION;
const S = globalThis.EXT_STRINGS;
assert.ok(P, 'plan-change.js did not publish OPS_PLAN_CHANGE');
assert.ok(F, 'plan-change-flow.js did not publish OPS_PLAN_CHANGE_FLOW');
const R = P.REASONS;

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

// ---- fixtures: the captured change ---------------------------------------------------------

const SL = 'SL-DF-9566406-91967-76';
const ACC = 'ACC-DF-10922204-59530-38';
const REF = 'd2c1a6f0-5c2e-4f7a-9d1b-2a6c0e9f4b77';
const UNLIMITED = 'cy-consumer-subscription-mini-mobile-regional-increased-0526';
const ROAM_100 = 'cy-consumer-subscription-roam-100-0526';
const ROAM_100_OLD = 'cy-consumer-subscription-roam-100';
const RESIDENTIAL = 'cy-consumer-subscription-residential';
// M1696's catalogue (read 2026-10-04): the same two packages under other ids.
const GR_100 = 'gr-consumer-subscription-roam-100-0526';
const GR_UNLIMITED = 'gr-consumer-subscription-mini-mobile-regional-increased-0526';
const GR_RESIDENTIAL = 'gr-consumer-subscription-residential-100-mbps-0526';
const NOW = Date.parse('2026-10-03T16:40:00Z');

/**
 * What LEVANT's `ProviderPlanValue::packageForSubscription()` answers for the
 * fixture products — account-context's `provider_plan` / `offered_plans`
 * (OperationsAccountContextTest pins the server's real answers for the `gr-`
 * ids). The extension holds no such table: this is the SERVER's part.
 *
 * Each answer is `{package, source}` (0.10.8): `known_product_id` for an id
 * in the server's map — every id here, the two `gr-` ones M1696 showed
 * included — and `description` for a product recognised only from
 * Starlink's words, which ProviderEvidenceValuesTest pins on the server.
 * What these rules depend on is that shape and the echoed current product.
 */
const known = (pkg) => ({ package: pkg, source: 'known_product_id' });
const described = (pkg) => ({ package: pkg, source: 'description' });
const NO_PLAN = { package: null, source: 'unknown' };
const SERVER = {
  [ROAM_100]: known('100gb'), [ROAM_100_OLD]: known('100gb'), [UNLIMITED]: known('unlimited'),
  [GR_100]: known('100gb'), [GR_UNLIMITED]: known('unlimited'),
};
/** LEVANT's naming of one read, as `levantPlans()` hands it to the rules. */
const named = (input, server = SERVER) => {
  const sub = input.serviceLine && input.serviceLine.content ? input.serviceLine.content.subscription : null;
  const list = input.changeOptions && input.changeOptions.content && Array.isArray(input.changeOptions.content.changeOptions)
    ? input.changeOptions.content.changeOptions : [];
  const offered = {};
  for (const o of list) {
    const id = o && o.productResponse ? o.productResponse.productId : null;
    if (typeof id === 'string' && o.productResponse.isStandby !== true) offered[id] = server[id] || NO_PLAN;
  }
  const self = sub ? server[sub.productId] || NO_PLAN : NO_PLAN;
  return { currentProductId: sub ? sub.productId : null, current: self.package, currentSource: self.source, offered };
};

const UP = { reference: 'PLN0001', current_package: '100gb', target_package: 'unlimited', revision: 0, execution: null, automated_execution_enabled: true };
const NEXT = { ...UP, reference: 'PLN0003', commercial_selection: { plan_id: 44, plan_change_timing: 'next_cycle' } };
const CUSTOM_UNLIMITED = 'catalog-roam-unlimited-v2';
const DOWN = { reference: 'PLN0002', current_package: 'unlimited', target_package: '100gb', revision: 0, execution: null };

const subscription = (overrides = {}) => ({
  subscriptionReferenceId: REF, productId: ROAM_100, productDescription: 'التجوال - 100 غيغابايت',
  delayedProductId: null, delayedDataPoolId: null, dataPoolId: null, consumeFromPool: false,
  endDate: null, active: true, canChangeService: true, canResumeService: false,
  pendingActivation: false, isPaused: false, isSuspended: false, isStandby: false, isStandbyPending: false,
  ...overrides,
});
const serviceLine = (sub = subscription(), acc = ACC) => ({ content: { accountReferenceId: acc, subscription: sub, userTerminals: [] } });

const recurring = (monthly) => [{ effectiveTimestamp: '2026-10-15T00:00:00+00:00', amount: monthly, isoCurrencyCode: 'EUR', productType: 0, transactionType: 0 }];
const now = (monthly, charge, credit = 0) => ({
  effectiveTimestamp: null, recurringCharges: recurring(monthly), recurringAmount: monthly, dataBlocks: [],
  immediateCharges: [
    { amount: charge, isoCurrencyCode: 'EUR', transactionType: 0 },
    ...(credit ? [{ amount: -credit, isoCurrencyCode: 'EUR', transactionType: 2 }] : []),
  ],
  oneTimeAmount: Math.round((charge - credit) * 100) / 100,
});
const nextCycle = (monthly) => ({
  effectiveTimestamp: '2026-10-15T00:00:00+00:00', immediateCharges: [], recurringCharges: recurring(monthly),
  oneTimeAmount: 0, recurringAmount: monthly, dataBlocks: [],
});
const option = (productId, variants, response = {}) => ({ productResponse: { productId, name: productId === UNLIMITED ? 'Roam Unlimited' : productId === RESIDENTIAL ? 'Residential' : 'Roam 100GB', ...response }, variants });

const options = ({ current = ROAM_100, pending = null, list } = {}) => ({ content: {
  currentProduct: { productId: current, isoCurrencyCode: 'EUR', isStandby: false },
  pendingProduct: pending,
  changeOptions: list || [
    option(UNLIMITED, [nextCycle(95), now(95, 21.6)]),
    option(RESIDENTIAL, [now(75, 10)]),
    option('cy-standby-mode', [now(5, 1)], { isStandby: true }),
  ],
} });

// The same account after the change: on Unlimited, nothing pending.
const downOptions = (list) => options({ current: UNLIMITED, list: list || [option(ROAM_100, [nextCycle(45), now(45, 12.4, 3.1)]), option(RESIDENTIAL, [now(75, 10)])] });
const up = (o = {}) => ({ serviceLine: serviceLine(o.sub), changeOptions: o.options || options() });

const plan = (input, request = UP, packages = named(input)) => P.evaluate({ ...input, packages, request });
const namedCustom = (input) => ({ ...named(input), offered: { ...named(input).offered, [CUSTOM_UNLIMITED]: { package: 'unlimited', source: 'commercial_mapping', commercial_plan_id: 44 } } });
const refusedWith = (result, reason) => {
  assert.equal(result.ok, false, 'it was allowed');
  assert.ok(result.reasons.includes(reason), `expected ${reason}, got ${result.reasons.join(',')}`);
};

// ---- the rules on one read -----------------------------------------------------------------

await check('100 GB → Unlimited: the approved request names the target, and Starlink\'s Unlimited product is the one chosen', async () => {
  const r = plan(up());
  assert.equal(r.ok, true, r.reasons && r.reasons.join(','));
  assert.equal(r.plan.currentPackage, '100gb');
  assert.equal(r.plan.targetPackage, 'unlimited');
  assert.equal(r.plan.targetProductId, UNLIMITED);
  assert.equal(r.plan.subscriptionReferenceId, REF);
  assert.equal(r.plan.accountReferenceId, ACC);
  assert.equal(r.plan.targetName, 'Roam Unlimited');
});

await check('Unlimited → 100 GB: the opposite request, the 100 GB product — never the other way round', async () => {
  const input = { serviceLine: serviceLine(subscription({ productId: UNLIMITED, productDescription: 'Roam Unlimited' })), changeOptions: downOptions() };
  const r = plan(input, DOWN);
  assert.equal(r.ok, true, r.reasons && r.reasons.join(','));
  assert.equal(r.plan.targetProductId, ROAM_100);
  assert.equal(r.plan.targetPackage, '100gb');
  // The UP request on an Unlimited line is the moved-plan refusal, not a downgrade.
  refusedWith(plan(input, UP), R.PLAN_CHANGED_SINCE_REQUEST);
});

await check('the line moved since the request was filed: refused first, naming both — the request is not reversed', async () => {
  const onUnlimited = { serviceLine: serviceLine(subscription({ productId: UNLIMITED })), changeOptions: options({ current: UNLIMITED }) };
  const r = plan(onUnlimited, UP);
  assert.equal(r.reasons[0], R.PLAN_CHANGED_SINCE_REQUEST);
  assert.equal(r.livePackage, 'unlimited');
  const text = F.failureMessage({ state: 'refused_by_rules', reasons: r.reasons, request: P.requestPair(UP), livePackage: r.livePackage });
  for (const part of ['⚠️ تغيّرت الباقة منذ إنشاء الطلب', 'الطلب: من باقة 100 GB إلى الباقة المفتوحة', 'Starlink الآن: الباقة المفتوحة', 'راجع الطلب قبل التنفيذ.']) {
    assert.ok(text.includes(part), `missing «${part}» in ${text}`);
  }
});

await check('never Residential, Standby or any product LEVANT does not sell — even as the only option', async () => {
  const onlyOthers = options({ list: [option(RESIDENTIAL, [now(75, 10)]), option('cy-standby-mode', [now(5, 1)], { isStandby: true })] });
  refusedWith(plan(up({ options: onlyOthers })), R.TARGET_NOT_OFFERED);
  // A Residential CURRENT plan is not one of LEVANT's: nothing to move from.
  const residential = { serviceLine: serviceLine(subscription({ productId: RESIDENTIAL, productDescription: 'Roam Residential 100GB' })), changeOptions: options({ current: RESIDENTIAL }) };
  refusedWith(plan(residential), R.CURRENT_PLAN_UNSUPPORTED);
  // A name the PAGE shows decides nothing: only LEVANT's naming of the id counts.
  const lookalike = options({ list: [option('cy-consumer-subscription-roam-unlimited-new', [now(95, 21.6)], { name: 'Roam Unlimited' })] });
  refusedWith(plan(up({ options: lookalike })), R.TARGET_NOT_OFFERED);
});

await check('only the «from now» variant: the next-cycle one is never chosen, and without «now» nothing is', async () => {
  const r = plan(up());
  assert.equal(r.plan.dueNow.amount, 21.6, 'the next-cycle variant was priced');
  refusedWith(plan(up({ options: options({ list: [option(UNLIMITED, [nextCycle(95)])] }) })), R.NO_IMMEDIATE_VARIANT);
  refusedWith(plan(up({ options: options({ list: [option(UNLIMITED, [now(95, 21.6), now(95, 22)])] }) })), R.AMBIGUOUS_IMMEDIATE_VARIANT);
});

await check('the target exists exactly once: two products of the target package, or one product twice, is a guess', async () => {
  const twoIds = options({ current: UNLIMITED, list: [option(ROAM_100, [now(45, 12)]), option(ROAM_100_OLD, [now(45, 12)])] });
  refusedWith(plan({ serviceLine: serviceLine(subscription({ productId: UNLIMITED })), changeOptions: twoIds }, DOWN), R.TARGET_AMBIGUOUS);
  const twice = options({ list: [option(UNLIMITED, [now(95, 21.6)]), option(UNLIMITED, [now(95, 21.6)])] });
  refusedWith(plan(up({ options: twice })), R.TARGET_AMBIGUOUS);
});

await check('the preview: the new monthly price and what is due now, charges and credits apart', async () => {
  const r = plan({ serviceLine: serviceLine(subscription({ productId: UNLIMITED })), changeOptions: downOptions() }, DOWN);
  assert.deepEqual(r.plan.recurring, { amount: 45, currency: 'EUR', effectiveDate: '2026-10-15' });
  assert.deepEqual(r.plan.dueNow, { amount: 9.3, currency: 'EUR', charges: [12.4], credits: [-3.1] });
  // A due amount that does not equal its lines is never shown, never sent.
  const broken = now(95, 21.6);
  broken.oneTimeAmount = 21.59;
  refusedWith(plan(up({ options: options({ list: [option(UNLIMITED, [broken])] }) })), R.PRICING_UNREADABLE);
});

await check('next-cycle timing selects only the selected mapped SKU and an exact delayed variant', async () => {
  const input = up({ options: options({ list: [option(CUSTOM_UNLIMITED, [nextCycle(95)])] }) });
  const selected = plan(input, NEXT, namedCustom(input));
  assert.equal(selected.ok, true, selected.reasons && selected.reasons.join(','));
  assert.equal(selected.plan.targetProductId, CUSTOM_UNLIMITED);
  assert.equal(selected.plan.timing, 'next_cycle');
  assert.equal(selected.plan.effectiveTimestamp, '2026-10-15T00:00:00+00:00');

  const wrongSku = plan(up({ options: options({ list: [option(UNLIMITED, [nextCycle(95)])] }) }), NEXT);
  refusedWith(wrongSku, R.TARGET_NOT_OFFERED);
  const noNextCycleInput = up({ options: options({ list: [option(CUSTOM_UNLIMITED, [now(95, 21.6)])] }) });
  refusedWith(plan(noNextCycleInput, NEXT, namedCustom(noNextCycleInput)), R.SCHEDULED_OPTION);
});

await check('only a plain active line: every other state is refused before anything is offered', async () => {
  const cases = [
    [{ active: false }, R.NOT_ACTIVE],
    [{ isPaused: true }, R.PAUSED],
    [{ isSuspended: true }, R.SUSPENDED],
    [{ isStandbyPending: true }, R.STANDBY],
    [{ canChangeService: false }, R.CANNOT_CHANGE],
    [{ endDate: '2026-10-15T00:00:00' }, R.STOP_SCHEDULED],
    [{ canResumeService: true }, R.STOP_SCHEDULED],
    [{ delayedProductId: UNLIMITED }, R.DELAYED_PRODUCT],
    [{ dataPoolId: 'pool-1' }, R.DATA_POOL],
    [{ pendingActivation: true }, R.PENDING_ACTIVATION],
    [{ subscriptionReferenceId: 'x' }, R.NO_REFERENCE],
    [{ canChangeService: undefined }, R.STATE_UNREADABLE],
  ];
  for (const [overrides, reason] of cases) refusedWith(plan(up({ sub: subscription(overrides) })), reason);
  refusedWith(plan(up({ options: options({ pending: { productId: UNLIMITED } }) })), R.PENDING_PRODUCT);
  refusedWith(plan(up({ options: options({ current: UNLIMITED }) })), R.CURRENT_PRODUCT_MISMATCH);
  refusedWith(plan(up({ options: { content: null } })), R.OPTIONS_UNREADABLE);
});

await check('Standby is the one classifier\'s: the line\'s flag, or its own product\'s when the flag is not read — and a contradiction writes nothing', async () => {
  const standbyProduct = (isStandby) => {
    const o = options();
    o.content.currentProduct.isStandby = isStandby;
    return o;
  };
  // The line in Standby, its own product saying so too.
  refusedWith(plan(up({ sub: subscription({ isStandby: true }), options: standbyProduct(true) })), R.STANDBY);
  // The line's flag not read; only the product says Standby — and LEVANT
  // (wrongly) names that product 100 GB, so nothing else would refuse.
  const unflagged = subscription();
  delete unflagged.isStandby;
  delete unflagged.isStandbyPending;
  refusedWith(plan(up({ sub: unflagged, options: standbyProduct(true) })), R.STANDBY);
  // The two disagree, either way round: nobody can vouch for the line.
  refusedWith(plan(up({ sub: subscription({ isStandby: true }), options: standbyProduct(false) })), R.STATE_UNREADABLE);
  refusedWith(plan(up({ sub: subscription({ isStandby: false }), options: standbyProduct(true) })), R.STATE_UNREADABLE);
  // The control: flag unread, product normal — an ordinary active line.
  assert.equal(plan(up({ sub: unflagged, options: standbyProduct(false) })).ok, true);
});

await check('no request, or a request that is not a move between the two packages, offers nothing', async () => {
  for (const bad of [null, {}, { ...UP, target_package: '100gb' }, { ...UP, target_package: 'residential' }, { ...UP, reference: '' }]) {
    refusedWith(plan(up(), bad), R.NO_REQUEST);
  }
});

// ---- 0.10.7: one package authority — LEVANT's, whatever the catalogue -------------------

const grLine = (productId, description) => serviceLine(subscription({ productId, productDescription: description }));
const grOptions = (current, list) => options({ current, list });

await check('the cy/gr matrix: each catalogue, each direction, the approved target and nothing else', async () => {
  const matrix = [
    ['cy 100 GB → Unlimited', ROAM_100, 'Roam 100GB', [option(UNLIMITED, [nextCycle(95), now(95, 21.6)]), option(RESIDENTIAL, [now(75, 10)])], UP, UNLIMITED],
    ['cy Unlimited → 100 GB', UNLIMITED, 'Roam Unlimited', [option(ROAM_100, [nextCycle(45), now(45, 12.4, 3.1)]), option(RESIDENTIAL, [now(75, 10)])], DOWN, ROAM_100],
    ['gr 100 GB → Unlimited', GR_100, 'التجوال - 100 غيغابايت', [option(GR_UNLIMITED, [now(95, 41.2)]), option(GR_RESIDENTIAL, [nextCycle(35), now(35, 9)]), option('gr-standby-mode', [nextCycle(10)], { isStandby: true })], UP, GR_UNLIMITED],
    ['gr Unlimited → 100 GB', GR_UNLIMITED, 'التجوال - غير محدود', [option(GR_100, [nextCycle(45), now(45, 12.5)]), option(GR_RESIDENTIAL, [now(35, 9)]), option('gr-standby-mode', [nextCycle(10)], { isStandby: true })], DOWN, GR_100],
  ];
  for (const [label, current, description, list, request, target] of matrix) {
    const input = { serviceLine: grLine(current, description), changeOptions: grOptions(current, list) };
    const r = plan(input, request);
    assert.equal(r.ok, true, `${label}: ${r.reasons && r.reasons.join(',')}`);
    assert.equal(r.plan.targetProductId, target, label);
    assert.equal(r.plan.targetPackage, request.target_package, label);
    assert.equal(r.plan.currentPackage, request.current_package, label);
    assert.deepEqual(P.preflight({ request, confirmed: r.plan }, { ...input, packages: named(input) }).request,
      X.buildPlanChangeUpdateRequest(REF, target, r.plan.timing), label);
  }
});

await check('a gr- current product is what LEVANT says it is — not a table here', async () => {
  const input = { serviceLine: grLine(GR_100, 'التجوال - 100 غيغابايت'), changeOptions: grOptions(GR_100, [option(GR_UNLIMITED, [now(95, 41.2)])]) };
  assert.equal(plan(input).ok, true);
  // The server cannot name it: refused, never guessed from the id or the words.
  refusedWith(plan(input, UP, named(input, { [GR_UNLIMITED]: known('unlimited') })), R.CURRENT_PLAN_UNSUPPORTED);
  // A naming of ANOTHER product is not this line's: refused.
  refusedWith(plan(input, UP, { ...named(input), currentProductId: ROAM_100 }), R.LEVANT_PLAN_UNAVAILABLE);
  // No naming at all: refused.
  refusedWith(plan(input, UP, null), R.LEVANT_PLAN_UNAVAILABLE);
  // A naming whose echo names no product (a description-only answer, or an
  // older server): nothing binds the package to this line — refused.
  refusedWith(plan(input, UP, { ...named(input), currentProductId: null }), R.LEVANT_PLAN_UNAVAILABLE);
  // LEVANT's definite "not this account" is said as itself, never "try later".
  const unmatched = plan(input, UP, { unmatched: true });
  refusedWith(unmatched, R.LEVANT_ACCOUNT_UNMATCHED);
  assert.equal(unmatched.reasons.includes(R.LEVANT_PLAN_UNAVAILABLE), false);
  assert.equal(F.failureMessage({ state: 'refused_by_rules', reasons: unmatched.reasons, request: P.requestPair(UP) }), S.ops_plan_change_refused_levant_account_unmatched);
  // After Confirm, LEVANT failing to answer is not «the line changed»: said alone.
  for (const reason of [R.LEVANT_PLAN_UNAVAILABLE, R.LEVANT_ACCOUNT_UNMATCHED]) {
    const text = F.failureMessage({ state: 'state_changed', reasons: [reason], request: P.requestPair(UP), livePackage: null });
    assert.equal(text, S['ops_plan_change_refused_' + reason], reason);
    assert.ok(!text.includes(S.ops_plan_change_state_changed), `${reason} was blamed on the line`);
  }
  // The control: a reason about the line keeps «تغيّر الخط…».
  assert.ok(F.failureMessage({ state: 'state_changed', reasons: [R.PAUSED], request: P.requestPair(UP), livePackage: null }).startsWith(S.ops_plan_change_state_changed));
  assert.equal('PLAN_PACKAGES' in X || 'SUPPORTED_PLANS' in X || 'packageOf' in P, false, 'a client-side product table came back');
});

await check('a gr- target is chosen through offered_plans, and only through it', async () => {
  const input = { serviceLine: grLine(GR_100, 'التجوال - 100 غيغابايت'), changeOptions: grOptions(GR_100, [option(GR_UNLIMITED, [now(95, 41.2)])]) };
  assert.equal(plan(input).plan.targetProductId, GR_UNLIMITED);
  // The same offer, LEVANT not naming it: there is no target.
  refusedWith(plan(input, UP, { ...named(input), offered: {} }), R.TARGET_NOT_OFFERED);
});

await check('an unknown catalogue or product stays refused — current or target', async () => {
  const unknown = 'xx-consumer-subscription-mystery-0726';
  const asCurrent = { serviceLine: grLine(unknown, 'Mystery'), changeOptions: grOptions(unknown, [option(GR_UNLIMITED, [now(95, 41.2)])]) };
  refusedWith(plan(asCurrent), R.CURRENT_PLAN_UNSUPPORTED);
  const asTarget = { serviceLine: grLine(GR_100, 'التجوال - 100 غيغابايت'), changeOptions: grOptions(GR_100, [option(unknown, [now(95, 41.2)])]) };
  refusedWith(plan(asTarget), R.TARGET_NOT_OFFERED);
});

await check('Residential and Standby are never a target, in either catalogue', async () => {
  const onlyOthers = { serviceLine: grLine(GR_100, 'التجوال - 100 غيغابايت'), changeOptions: grOptions(GR_100, [option(GR_RESIDENTIAL, [now(35, 9)]), option('gr-standby-mode', [now(10, 3)], { isStandby: true })]) };
  refusedWith(plan(onlyOthers), R.TARGET_NOT_OFFERED);
  // Even a LEVANT that named them a package: Standby is skipped by its own flag.
  const misnamed = { ...named(onlyOthers), offered: { [GR_RESIDENTIAL]: NO_PLAN, 'gr-standby-mode': known('unlimited') } };
  refusedWith(plan(onlyOthers, UP, misnamed), R.TARGET_NOT_OFFERED);
});

await check('two gr- products of the target package are a guess, refused', async () => {
  const twice = { serviceLine: grLine(GR_100, 'التجوال - 100 غيغابايت'), changeOptions: grOptions(GR_100, [option(GR_UNLIMITED, [now(95, 41.2)]), option('gr-consumer-subscription-roam-unlimited-0626', [now(99, 40)])]) };
  refusedWith(plan(twice, UP, named(twice, { ...SERVER, 'gr-consumer-subscription-roam-unlimited-0626': known('unlimited') })), R.TARGET_AMBIGUOUS);
  // Two candidates where one is named only from its words: still a guess, still refused.
  refusedWith(plan(twice, UP, named(twice, { ...SERVER, 'gr-consumer-subscription-roam-unlimited-0626': described('unlimited') })), R.TARGET_AMBIGUOUS);
});

await check('the line\'s own product, listed among the offers, is never the target — whatever it is named', async () => {
  // Starlink lists the current product among the options (seen on M1696).
  const input = { serviceLine: grLine(GR_100, 'التجوال - 100 غيغابايت'), changeOptions: grOptions(GR_100, [option(GR_100, [now(45, 0)]), option(GR_UNLIMITED, [now(95, 41.2)])]) };
  assert.equal(plan(input).plan.targetProductId, GR_UNLIMITED);
  // Even if LEVANT named the offered copy of the current product the target package.
  const confused = { ...named(input), offered: { [GR_100]: known('unlimited') } };
  refusedWith(plan(input, UP, confused), R.TARGET_NOT_OFFERED);
});

await check('a forged package label on the page makes no unknown product executable', async () => {
  const unknown = 'xx-consumer-subscription-mystery-0726';
  const forged = { serviceLine: grLine(GR_100, 'التجوال - 100 غيغابايت'), changeOptions: grOptions(GR_100, [
    option(unknown, [now(95, 41.2)], { name: 'Roam Unlimited', package: 'unlimited', levantPackage: 'unlimited', target_package: 'unlimited' }),
  ]) };
  refusedWith(plan(forged), R.TARGET_NOT_OFFERED);
  // A value LEVANT never sends, or a name LEVANT never gave, names nothing.
  for (const offered of [{ [unknown]: 'unlimited' }, { [unknown]: known('Unlimited') }, { [unknown]: known('gold') }, Object.create({ [unknown]: known('unlimited') })]) {
    refusedWith(plan(forged, UP, { ...named(forged), offered }), R.TARGET_NOT_OFFERED);
  }
  // The control: LEVANT naming it BY ID is what makes it the target.
  assert.equal(plan(forged, UP, { ...named(forged), offered: { [unknown]: known('unlimited') } }).ok, true);
});

// ---- 0.10.8: recognised is not trusted — a write needs ids the server knows ---------------

await check('1/2. known ids allow the write — the cy- pair and the gr- pair M1696 showed', async () => {
  for (const [current, target, description] of [[ROAM_100, UNLIMITED, 'Roam 100GB'], [GR_100, GR_UNLIMITED, 'التجوال - 100 غيغابايت']]) {
    const input = { serviceLine: grLine(current, description), changeOptions: grOptions(current, [option(target, [now(95, 41.2)])]) };
    const packages = named(input);
    assert.equal(packages.currentSource, 'known_product_id');
    assert.equal(packages.offered[target].source, 'known_product_id');
    const r = plan(input);
    assert.equal(r.ok, true, `${current}: ${r.reasons && r.reasons.join(',')}`);
    assert.equal(r.plan.targetProductId, target);
  }
});

await check('3/4. a product LEVANT recognises only from its words is shown, never written — current or target', async () => {
  const input = { serviceLine: grLine(GR_100, 'التجوال - 100 غيغابايت'), changeOptions: grOptions(GR_100, [option(GR_UNLIMITED, [now(95, 41.2)])]) };
  // The line's own product named from its words: recognised (no «unknown
  // package»), refused for the write.
  const current = plan(input, UP, named(input, { ...SERVER, [GR_100]: described('100gb') }));
  assert.deepEqual(current.reasons, [R.PROVIDER_PRODUCT_NOT_TRUSTED]);
  assert.equal(current.livePackage, '100gb', 'a recognised package was dropped');
  // The target named from its words.
  const target = plan(input, UP, named(input, { ...SERVER, [GR_UNLIMITED]: described('unlimited') }));
  assert.deepEqual(target.reasons, [R.PROVIDER_PRODUCT_NOT_TRUSTED]);
  for (const result of [current, target]) {
    assert.ok(!result.reasons.includes(R.CURRENT_PLAN_UNSUPPORTED) && !result.reasons.includes(R.TARGET_NOT_OFFERED), 'a recognised product was called unknown');
  }
  // The words the employee reads are the owner's, not «unknown package».
  assert.equal(F.failureMessage({ state: 'refused_by_rules', reasons: target.reasons, request: P.requestPair(UP) }),
    'تم التعرف على الباقة، لكن إصدار Starlink هذا لم يُعتمد بعد للتنفيذ من LEVANT. لم يُرسل أي طلب.');
  // An unknown source, a missing one (an older server) or a near-miss spelling is not trusted either.
  for (const plan2 of [{ package: 'unlimited', source: 'unknown' }, { package: 'unlimited' }, { package: 'unlimited', source: 'Known_Product_Id' }]) {
    refusedWith(plan(input, UP, named(input, { ...SERVER, [GR_UNLIMITED]: plan2 })), R.PROVIDER_PRODUCT_NOT_TRUSTED);
  }
  refusedWith(plan(input, UP, { ...named(input), currentSource: undefined }), R.PROVIDER_PRODUCT_NOT_TRUSTED);
});

await check('6. nothing on the page can upgrade words to a known id', async () => {
  // Starlink's own product fields carry no say in how LEVANT knows a product.
  const input = { serviceLine: grLine(GR_100, 'التجوال - 100 غيغابايت', ), changeOptions: grOptions(GR_100, [
    option(GR_UNLIMITED, [now(95, 41.2)], { source: 'known_product_id', trusted: true, trustedForProviderWrite: true }),
  ]) };
  input.serviceLine.content.subscription.source = 'known_product_id';
  refusedWith(plan(input, UP, named(input, { ...SERVER, [GR_UNLIMITED]: described('unlimited') })), R.PROVIDER_PRODUCT_NOT_TRUSTED);
  refusedWith(plan(input, UP, named(input, { ...SERVER, [GR_100]: described('100gb') })), R.PROVIDER_PRODUCT_NOT_TRUSTED);
});

await check('8. Residential is never a write target — even named from words as a plan LEVANT sells', async () => {
  const input = { serviceLine: grLine(GR_100, 'التجوال - 100 غيغابايت'), changeOptions: grOptions(GR_100, [option(GR_RESIDENTIAL, [now(35, 9)])]) };
  refusedWith(plan(input), R.TARGET_NOT_OFFERED);
  refusedWith(plan(input, UP, named(input, { ...SERVER, [GR_RESIDENTIAL]: described('unlimited') })), R.PROVIDER_PRODUCT_NOT_TRUSTED);
});

await check('the panel says why before anybody presses — and never hides it', async () => {
  const matched = (details, live) => ({ state: 'matched', account: { account_number: '501', details }, providerPlan: live ? { package: live } : null });
  assert.deepEqual(P.displayGate(matched({ open_plan_change: UP }, '100gb')), { ok: true, request: P.requestPair(UP) });
  assert.equal(P.displayGate(matched({ open_plan_change: null }, '100gb')).reason, 'no_request');
  assert.equal(P.displayGate(matched(null, '100gb')).reason, 'outside_scope');
  assert.equal(P.displayGate(matched({ open_plan_change: UP }, 'unlimited')).reason, R.PLAN_CHANGED_SINCE_REQUEST);
  assert.equal(P.displayGate({ state: 'unavailable', account: null }).reason, 'levant_unknown');
  // Already asked of Starlink (0.10.5): never offered again, whatever the line shows.
  for (const hold of ['in_progress', 'unresolved', 'verified']) {
    assert.equal(P.displayGate(matched({ open_plan_change: { ...UP, execution: hold } }, '100gb')).reason, 'held_' + hold);
  }
  // The master automated-plan-change kill-switch (echoed by account-context),
  // FAIL-CLOSED: offered ONLY on an explicit `true`. `false`, and a MISSING
  // field (an older server), both show the request to complete by hand.
  const off = P.displayGate(matched({ open_plan_change: { ...UP, automated_execution_enabled: false } }, '100gb'));
  assert.equal(off.ok, false);
  assert.equal(off.reason, R.AUTOMATION_OFF);
  assert.ok(off.request, 'the request is still carried so the panel can show it');
  const { automated_execution_enabled: _dropped, ...noFlag } = UP;
  assert.equal(P.displayGate(matched({ open_plan_change: noFlag }, '100gb')).reason, R.AUTOMATION_OFF, 'a missing switch field must fail closed, not be offered');
  assert.equal(P.displayGate(matched({ open_plan_change: { ...UP, automated_execution_enabled: true } }, '100gb')).ok, true);
  assert.equal(S.ops_plan_change_refused_automation_off, 'التغيير الآلي للباقات متوقف حالياً — نفّذ الطلب يدوياً عند ستارلينك. لم يُرسل أي تغيير.');
  // A held (in-flight/unresolved) request still reads as held even with the
  // switch off: the hold is said first, so an unresolved write is never masked
  // by "complete by hand".
  assert.equal(P.displayGate(matched({ open_plan_change: { ...UP, execution: 'unresolved', automated_execution_enabled: false } }, '100gb')).reason, 'held_unresolved');
  // A request with no revision (an older LEVANT) cannot be claimed, so it is not offered.
  const { revision, ...older } = UP;
  assert.equal(revision, 0);
  assert.equal(P.displayGate(matched({ open_plan_change: older }, '100gb')).reason, 'no_request');
  assert.equal(S.act_refused_no_plan_change_request, 'لا يوجد طلب تغيير باقة معتمد وجاهز للتنفيذ.');
});

// ---- the sequence --------------------------------------------------------------------------

const ACCEPTED = { reached: true, status: 200, json: { errors: [], warnings: [], information: [], isValid: true } };
const PROVEN = { path: `/api/webagg/v1/public/subscriptions/line/${REF}/product/${UNLIMITED}/update?schedule=false`, body: '{}' };
const ok = (request = UP) => ({ state: 'ok', request, accountNumber: '501' });
const CORRELATION = 'c0ffee00-0000-4000-8000-000000000002';
const EXECUTION = { id: 'e0e0e0e0-0000-4000-8000-000000000003', correlationId: CORRELATION };
const GRANTED = { state: 'granted', execution: EXECUTION };

/**
 * `claim` is LEVANT's answer to the execution claim — a value, or a function
 * of the request (a shared fake server, for the race). `guardFails` makes this
 * browser's quick key throw, as a full or broken storage would.
 */
function harness({ reads = [up(), up()], levant = [ok(), ok()], answers = [true], sent = ACCEPTED, verified = true, recent = [], pageLine = () => SL, claim = GRANTED, resultOk = true, guardFails = false, plans = (state) => named(state) } = {}) {
  const order = [];
  const calls = { reads: 0, levant: 0, plans: [], confirms: [], sends: [], readsAtSend: null, reports: [], guard: [], correlations: [], syncs: [], followUps: [], claims: [], results: [] };
  const io = {
    serviceLineId: SL,
    currentServiceLineId: pageLine,
    recentlyChanged: async () => (recent.length ? recent.shift() : false),
    setGuard: async (on) => {
      calls.guard.push(on);
      order.push('guard:' + on);
      if (guardFails) throw new Error('QUOTA_BYTES quota exceeded');
    },
    claim: async (request, products) => {
      calls.claims.push(request);
      calls.claimProducts = (calls.claimProducts || []).concat([products]);
      order.push('claim');
      return typeof claim === 'function' ? claim(request) : claim;
    },
    result: async (execution, outcome, details) => {
      calls.results.push({ execution, outcome, details });
      order.push('result:' + outcome);
      return { ok: resultOk };
    },
    levantRequest: async () => {
      const next = levant[Math.min(calls.levant, levant.length - 1)];
      calls.levant++;
      order.push('levant');
      return next;
    },
    readState: async () => {
      const next = reads[Math.min(calls.reads, reads.length - 1)];
      calls.reads++;
      order.push('read');
      if (next instanceof Error) throw next;
      return structuredClone(next);
    },
    levantPlans: async (state) => {
      calls.plans.push(structuredClone(state));
      order.push('plans');
      return plans(state, calls.plans.length);
    },
    now: () => NOW,
    confirm: async (arg) => {
      calls.confirms.push(arg);
      order.push('confirm');
      return answers.length ? answers.shift() : false;
    },
    recordContext: async () => ({ serviceLineId: SL }),
    send: async (request) => {
      calls.sends.push(request);
      calls.readsAtSend = calls.reads;
      order.push('send');
      return sent;
    },
    verify: async (reference, productId) => {
      order.push('verify');
      calls.verifyArgs = [reference, productId];
      return typeof verified === 'object' ? verified : verified ? { verified: true, reason: null } : { verified: false, reason: 'not_changed' };
    },
    report: async (event) => { calls.reports.push(event); order.push('report:' + event.result); return { ok: true }; },
    rememberCorrelation: async (id) => { calls.correlations.push(id); order.push('correlate'); },
    sync: async (id) => { calls.syncs.push(id); order.push('sync'); return { answered: true, view: { ok: true, text: 'ok' } }; },
    followUp: async (id, proof) => { calls.followUps.push({ id, proof }); order.push('followUp'); return { answered: false, queued: true, view: { ok: true, text: 'queued' } }; },
    progress: () => {},
  };
  return { io, calls, order };
}

const noWrite = (outcome, calls, state) => {
  assert.equal(calls.sends.length, 0, 'a provider write was sent');
  assert.equal(calls.results.length, 0, 'a result was reported for a write that never happened');
  assert.deepEqual(calls.guard, [], 'the write guard was taken for a write that never happened');
  assert.equal(calls.reports.length, 0, 'an operation was recorded for a write that never happened');
  assert.equal(outcome.state, state);
};

await check('no approved, actionable request in LEVANT: nothing is read from Starlink and nothing is written', async () => {
  for (const why of ['none', 'outside_scope', 'unmatched', 'unavailable']) {
    const { io, calls } = harness({ levant: [{ state: why }] });
    const outcome = await F.run(io);
    noWrite(outcome, calls, 'no_request');
    assert.equal(calls.reads, 0, 'Starlink was read without a request');
    assert.equal(calls.confirms.length, 0);
  }
  assert.equal(F.failureMessage({ state: 'no_request', why: 'none' }), 'لا يوجد طلب تغيير باقة معتمد وجاهز للتنفيذ.');
  assert.equal(F.failureMessage({ state: 'no_request', why: 'unavailable' }), S.ops_plan_change_levant_unavailable);
});

await check('the line moved since the request: no dialog, no write, the request shown as it is', async () => {
  const moved = up({ sub: subscription({ productId: UNLIMITED }), options: options({ current: UNLIMITED }) });
  const { io, calls } = harness({ reads: [moved] });
  const outcome = await F.run(io);
  noWrite(outcome, calls, 'refused_by_rules');
  assert.equal(calls.confirms.length, 0, 'a dialog offered the change anyway');
  assert.equal(outcome.reasons[0], R.PLAN_CHANGED_SINCE_REQUEST);
  assert.ok(F.failureMessage(outcome).includes('Starlink الآن: الباقة المفتوحة'));
});

await check('the fresh read is named again: LEVANT\'s answer for it decides, not the dialog\'s', async () => {
  // The fresh read's products, named again — the second naming sees the fresh read.
  const { io, calls } = harness();
  await F.run(io);
  assert.equal(calls.plans.length, 2);
  assert.equal(calls.plans[1].changeOptions.content.changeOptions[0].productResponse.productId, UNLIMITED);
  // LEVANT cannot name the fresh read: no write.
  for (const second of [null, { currentProductId: ROAM_100, current: '100gb', currentSource: 'known_product_id', offered: {} }]) {
    const run = harness({ plans: (state, n) => (n === 1 ? named(state) : second) });
    const outcome = await F.run(run.io);
    noWrite(outcome, run.calls, 'state_changed');
    assert.equal(run.calls.claims.length, 0, 'a claim was taken on an unnamed read');
  }
  // LEVANT names the fresh read's target as the OTHER package: never sent.
  const flipped = harness({ plans: (state, n) => (n === 1 ? named(state) : named(state, { ...SERVER, [UNLIMITED]: known('100gb') })) });
  noWrite(await F.run(flipped.io), flipped.calls, 'state_changed');
});

await check('4. words-only through the whole sequence: no dialog, no claim, no POST — before or after Confirm', async () => {
  // Before the dialog: refused by the rules.
  const words = (state) => named(state, { ...SERVER, [UNLIMITED]: described('unlimited') });
  const before = harness({ plans: words });
  const refused = await F.run(before.io);
  noWrite(refused, before.calls, 'refused_by_rules');
  assert.equal(before.calls.confirms.length, 0, 'a dialog was opened');
  assert.deepEqual(refused.reasons, [R.PROVIDER_PRODUCT_NOT_TRUSTED]);
  // After Confirm the fresh read is named from words only: no claim, no write,
  // and it is LEVANT's answer — never «تغيّر الخط».
  const after = harness({ plans: (state, n) => (n === 1 ? named(state) : words(state)) });
  const outcome = await F.run(after.io);
  noWrite(outcome, after.calls, 'state_changed');
  assert.equal(after.calls.claims.length, 0, 'a claim was taken for a words-only product');
  assert.ok(!F.failureMessage(outcome).includes(S.ops_plan_change_state_changed));
});

await check('7. the claim carries both product ids, and LEVANT\'s own refusal of them sends nothing', async () => {
  const { io, calls } = harness();
  await F.run(io);
  // Both ids, and Starlink's own words for them — LEVANT classifies by these, the page decides nothing.
  assert.deepEqual(calls.claimProducts, [{ currentProductId: ROAM_100, targetProductId: UNLIMITED, currentDescription: 'التجوال - 100 غيغابايت', targetDescription: null, subscriptionReferenceId: REF }]);
  // The server's word on the ids is final: refused there, nothing is sent.
  const refused = harness({ claim: { state: 'refused', reason: 'provider_product_not_trusted' } });
  const outcome = await F.run(refused.io);
  assert.equal(refused.calls.sends.length, 0, 'a write went past the server\'s refusal');
  assert.equal(outcome.state, 'claim_refused');
  assert.equal(F.failureMessage(outcome), S.ops_plan_change_refused_provider_product_not_trusted);
});

await check('a gr- account through the whole sequence: one POST, for the gr- target LEVANT named', async () => {
  const gr = { serviceLine: grLine(GR_100, 'التجوال - 100 غيغابايت'), changeOptions: grOptions(GR_100, [option(GR_UNLIMITED, [now(95, 41.2)]), option(GR_RESIDENTIAL, [now(35, 9)])]) };
  const { io, calls } = harness({ reads: [gr, gr] });
  const outcome = await F.run(io);
  assert.equal(outcome.state, 'verified');
  assert.deepEqual(calls.sends, [X.buildPlanChangeUpdateRequest(REF, GR_UNLIMITED, 'immediate')]);
});

await check('cancel: zero writes, nothing recorded, no guard', async () => {
  const { io, calls } = harness({ answers: [false] });
  noWrite(await F.run(io), calls, 'cancelled');
  assert.equal(calls.reads, 1);
});

await check('the happy path: exactly ONE POST, at the captured path with {}, on a read taken AFTER Confirm', async () => {
  const { io, calls, order } = harness();
  const outcome = await F.run(io);
  assert.equal(outcome.state, 'verified');
  assert.equal(calls.sends.length, 1);
  assert.deepEqual(calls.sends[0], PROVEN);
  assert.equal(calls.readsAtSend, 2, 'the write was made on the dialog\'s read');
  // 0.10.7: LEVANT names the products of EACH read — the fresh one included —
  // before the rules run on it.
  assert.deepEqual(order.slice(0, 11), ['levant', 'read', 'plans', 'confirm', 'read', 'plans', 'levant', 'claim', 'guard:true', 'levant', 'send'],
    'the order around the write is not: confirm, re-read, LEVANT names it again, LEVANT again, LEVANT\'s claim, the write guard, a LAST switch re-check, then the one write');
  assert.equal(calls.plans.length, 2);
  assert.deepEqual(calls.claims, [UP], 'the claim did not name the request the employee confirmed');
  assert.deepEqual(calls.verifyArgs, [REF, UNLIMITED]);
  // The dialog had what it shows.
  const shown = calls.confirms[0];
  assert.equal(shown.accountNumber, '501');
  assert.equal(shown.plan.recurring.amount, 95);
  assert.equal(shown.plan.dueNow.amount, 21.6);
});

await check('the quote moved after Confirm: a NEW confirmation on the new figures, and no write until it is given', async () => {
  const moved = up({ options: options({ list: [option(UNLIMITED, [nextCycle(95), now(95, 21.9)])] }) });
  const declined = harness({ reads: [up(), moved], answers: [true, false] });
  noWrite(await F.run(declined.io), declined.calls, 'cancelled');
  assert.equal(declined.calls.confirms.length, 2);
  assert.deepEqual(declined.calls.confirms[1].changed.fields, ['due_now_amount', 'charges']);
  assert.equal(declined.calls.confirms[1].changed.previous.dueNow.amount, 21.6);

  const accepted = harness({ reads: [up(), moved, moved], answers: [true, true] });
  const outcome = await F.run(accepted.io);
  assert.equal(outcome.state, 'verified');
  assert.equal(accepted.calls.sends.length, 1);
  assert.equal(accepted.calls.readsAtSend, 3, 'the re-confirmed figures were not read again');
});

await check('figures that keep moving stop after three confirmations, with nothing sent', async () => {
  const at = (charge) => up({ options: options({ list: [option(UNLIMITED, [now(95, charge)])] }) });
  const { io, calls } = harness({ reads: [at(21), at(22), at(23), at(24)], answers: [true, true, true, true] });
  noWrite(await F.run(io), calls, 'price_unstable');
  assert.equal(calls.confirms.length, F.MAX_CONFIRMATIONS);
});

await check('the product moved after Confirm: a new TARGET id is re-confirmed, a moved CURRENT plan is refused', async () => {
  // The same package, offered under its other catalogue id after Confirm.
  const renamed = options({ current: UNLIMITED, list: [option(ROAM_100_OLD, [now(45, 12.4, 3.1)])] });
  const down = (opts) => ({ serviceLine: serviceLine(subscription({ productId: UNLIMITED })), changeOptions: opts });
  const reconfirm = harness({ reads: [down(downOptions()), down(renamed)], levant: [ok(DOWN), ok(DOWN)], answers: [true, false] });
  noWrite(await F.run(reconfirm.io), reconfirm.calls, 'cancelled');
  assert.ok(reconfirm.calls.confirms[1].changed.fields.includes('target_product'));

  const otherwise = up({ sub: subscription({ productId: UNLIMITED }), options: options({ current: UNLIMITED }) });
  const refused = harness({ reads: [up(), otherwise] });
  const outcome = await F.run(refused.io);
  noWrite(outcome, refused.calls, 'state_changed');
  assert.equal(outcome.reasons[0], R.PLAN_CHANGED_SINCE_REQUEST);
  // Same package, another product id under the line: also a stop.
  const swapped = up({ sub: subscription({ productId: ROAM_100_OLD }), options: options({ current: ROAM_100_OLD }) });
  const stop = harness({ reads: [up(), swapped] });
  const why = await F.run(stop.io);
  noWrite(why, stop.calls, 'state_changed');
  assert.deepEqual(why.reasons, [R.CURRENT_PRODUCT_CHANGED]);
});

await check('the state moved after Confirm — another line, a pending change, another ACC: no write', async () => {
  const away = harness({ pageLine: () => 'SL-DF-1111111-11111-11' });
  noWrite(await F.run(away.io), away.calls, 'state_changed');
  const pending = harness({ reads: [up(), up({ options: options({ pending: { productId: UNLIMITED } }) })] });
  noWrite(await F.run(pending.io), pending.calls, 'state_changed');
  const acc = harness({ reads: [up(), { serviceLine: serviceLine(subscription(), 'ACC-OTHER-1-2-3'), changeOptions: options() }] });
  const outcome = await F.run(acc.io);
  noWrite(outcome, acc.calls, 'state_changed');
  assert.deepEqual(outcome.reasons, [R.ACCOUNT_CHANGED]);
  const failed = harness({ reads: [up(), new Error('network')] });
  noWrite(await F.run(failed.io), failed.calls, 'reread_failed');
});

await check('the request changed while the dialog was open — finished, converted, refused, another move: no write', async () => {
  // Converted since (a new revision), or another move, or another request.
  for (const second of [{ state: 'none' }, { state: 'unavailable' }, ok({ ...UP, reference: 'PLN9999' }), ok(DOWN), ok({ ...UP, revision: 1 })]) {
    const { io, calls } = harness({ levant: [ok(), second] });
    noWrite(await F.run(io), calls, 'request_changed');
    assert.equal(calls.claims.length, 0, 'a changed request was claimed');
  }
});

await check('a lost answer is never re-sent: one POST, the guard kept, a read decides later', async () => {
  const { io, calls } = harness({ sent: { reached: false, status: null, json: null }, verified: false });
  const outcome = await F.run(io);
  assert.equal(outcome.state, 'uncertain');
  assert.equal(calls.sends.length, 1, 'the write was sent again');
  assert.deepEqual(calls.guard, [true], 'the guard was lifted though Starlink may have acted');
  assert.equal(calls.reports[0].result, 'verification_unknown');
  assert.equal(calls.reports[0].errorCode, 'network');
  assert.equal(calls.syncs.length, 0, 'LEVANT was synced on an unknown');
  assert.deepEqual(calls.followUps[0].proof, { subscriptionReferenceId: REF, productId: UNLIMITED });
});

await check('HTTP 200 with the old plan still showing is NOT a success', async () => {
  const { io, calls } = harness({ verified: false });
  const outcome = await F.run(io);
  assert.equal(outcome.state, 'unverified');
  assert.equal(calls.sends.length, 1);
  assert.equal(calls.reports.length, 1);
  assert.equal(calls.reports[0].result, 'verification_unknown');
  assert.equal(calls.reports[0].details.verification, 'failed');
  assert.equal(calls.syncs.length, 0);
  assert.equal(calls.followUps.length, 1);
});

await check('a definite refusal from Starlink lifts the guard and records a failure; MFA is named', async () => {
  const refusal = harness({ sent: { reached: true, status: 400, json: { isValid: false, errors: [{ errorCode: 'MFA_PROTECTED_ENDPOINT' }] } } });
  const outcome = await F.run(refusal.io);
  assert.equal(outcome.state, 'mfa');
  assert.deepEqual(refusal.calls.guard, [true, false]);
  assert.equal(refusal.calls.reports[0].result, 'failure');
  assert.equal(refusal.calls.reports[0].errorCode, 'mfa_required');
  // 200 that is not valid is a refusal too, never a success.
  const invalid = harness({ sent: { reached: true, status: 200, json: { isValid: false, errors: [] } } });
  assert.equal((await F.run(invalid.io)).state, 'refused');
});

await check('verified: the event says so, then LEVANT is synced under the same correlation — in that order', async () => {
  const { io, calls, order } = harness();
  await F.run(io);
  const event = calls.reports[0];
  assert.equal(event.operation, 'service_plan_change');
  assert.equal(event.result, 'success');
  assert.equal(event.productId, UNLIMITED);
  assert.equal(event.previousValue, S.overlay_package_100gb);
  assert.equal(event.newValue, S.overlay_package_unlimited);
  assert.deepEqual(event.details, { schedule: false, is_immediate: true, verification: 'verified', http_status: 200 });
  assert.equal(event.correlationId, calls.syncs[0]);
  assert.deepEqual(calls.correlations, [calls.syncs[0]]);
  const at = (step) => order.indexOf(step);
  assert.ok(at('claim') < at('send') && at('send') < at('verify') && at('verify') < at('result:verified')
    && at('result:verified') < at('report:success') && at('report:success') < at('sync'), order.join(' '));
  assert.equal(calls.followUps.length, 0);
  // The correlation is LEVANT's, from the claim: the event, the sync and the remembered one.
  assert.equal(event.correlationId, CORRELATION);
  assert.deepEqual(calls.syncs, [CORRELATION]);
  assert.deepEqual(calls.results.map((r) => [r.execution.id, r.outcome]), [[EXECUTION.id, 'verified']]);
});

await check('next-cycle write is sent once with schedule=true and stays held until a later line read proves it applied', async () => {
  const input = up({ options: options({ list: [option(CUSTOM_UNLIMITED, [nextCycle(95)])] }) });
  const scheduled = harness({
    reads: [input, input], levant: [ok(NEXT), ok(NEXT)],
    plans: () => namedCustom(input),
    verified: { verified: true, scheduled: true, reason: null },
  });
  const outcome = await F.run(scheduled.io);
  assert.equal(outcome.state, 'scheduled');
  assert.equal(scheduled.calls.sends.length, 1);
  assert.match(scheduled.calls.sends[0].path, /catalog-roam-unlimited-v2\/update\?schedule=true$/);
  assert.deepEqual(scheduled.calls.results.map((result) => result.outcome), ['scheduled']);
  assert.equal(scheduled.calls.syncs.length, 0, 'the not-yet-applied change was synced as complete');
  assert.equal(scheduled.calls.reports[0].details.verification, 'scheduled');
});

// ---- LEVANT's claim: the only permission to write (0.10.5) ------------------------------

await check('the claim is refused — held by another tab, browser or Operator — and NOTHING is sent', async () => {
  for (const [hold, text] of [['in_progress', 'طلب تغيير الباقة قيد التنفيذ بالفعل.'], ['unresolved', S.ops_plan_change_held_unresolved], ['verified', S.ops_plan_change_held_verified]]) {
    const { io, calls } = harness({ claim: { state: 'refused', reason: 'plan_change_execution_exists', hold } });
    const outcome = await F.run(io);
    noWrite(outcome, calls, 'claim_refused');
    assert.equal(calls.claims.length, 1);
    assert.equal(F.failureMessage(outcome), text);
  }
  const stale = harness({ claim: { state: 'refused', reason: 'plan_change_not_claimable' } });
  const outcome = await F.run(stale.io);
  noWrite(outcome, stale.calls, 'claim_refused');
  assert.equal(F.failureMessage(outcome), S.ops_plan_change_request_changed);
});

await check('no answer to the claim is not a yes: LEVANT unreachable, a throw, or an answer without a correlation sends nothing', async () => {
  for (const claim of [{ state: 'unavailable' }, null, () => { throw new Error('bridge'); }, { state: 'granted', execution: { id: 'x' } }]) {
    const { io, calls } = harness({ claim });
    const outcome = await F.run(io);
    noWrite(outcome, calls, 'claim_refused');
    assert.equal(F.failureMessage(outcome), S.ops_plan_change_claim_unavailable);
  }
});

await check('the server refusing the claim because automation is off reads as complete-by-hand, not try-again', async () => {
  const { io, calls } = harness({ claim: { state: 'refused', reason: 'automated_plan_change_disabled' } });
  const outcome = await F.run(io);
  noWrite(outcome, calls, 'claim_refused');
  assert.equal(outcome.reason, 'automated_plan_change_disabled');
  assert.equal(F.failureMessage(outcome), S.ops_plan_change_refused_automation_off);
});

await check('a grant taken before the switch, then a stall: the LAST re-check before the write stops the send and releases the grant', async () => {
  // gate (ok), still (ok), then the pre-send re-check sees the switch OFF —
  // the first browser resumed after a stall and must not send its old grant.
  const { io, calls } = harness({ levant: [ok(), ok(), ok({ ...UP, automated_execution_enabled: false })] });
  const outcome = await F.run(io);
  assert.equal(outcome.state, 'claim_refused');
  assert.equal(outcome.reason, 'automated_plan_change_disabled');
  assert.equal(calls.claims.length, 1, 'the grant was taken (it is the pre-switch claim)');
  assert.equal(calls.sends.length, 0, 'the stalled browser still sent a write after the switch went off');
  // The write guard was set just before the re-check, then lifted when the send
  // was aborted — never left set over a write that did not happen.
  assert.deepEqual(calls.guard, [true, false], 'the write guard was not set-then-lifted around the aborted send');
  assert.equal(calls.results.length, 1, 'the grant was not released');
  assert.equal(calls.results[0].outcome, 'refused', 'the released grant records that nothing was sent');
  assert.equal(calls.reports.length, 0, 'an operation was recorded for a write that never happened');
  assert.equal(F.failureMessage(outcome), S.ops_plan_change_refused_automation_off);
});

await check('the pre-send re-check that cannot confirm the switch sends nothing and releases, rather than send a money write unconfirmed', async () => {
  const { io, calls } = harness({ levant: [ok(), ok(), { state: 'unavailable' }] });
  const outcome = await F.run(io);
  assert.equal(outcome.state, 'claim_refused');
  assert.equal(outcome.reason, 'unavailable');
  assert.equal(calls.sends.length, 0);
  assert.deepEqual(calls.guard, [true, false]);
  assert.equal(calls.results.length, 1);
  assert.equal(calls.results[0].outcome, 'refused');
});

await check('send prevented but the release is not confirmed: shown PENDING, never "complete by hand", until it is verified', async () => {
  // The re-check sees the switch off and sends nothing, but LEVANT does not
  // confirm the grant's release (result answers not-ok): the server may still
  // be holding the request, so the employee must NOT be told to do it by hand.
  const { io, calls } = harness({ levant: [ok(), ok(), ok({ ...UP, automated_execution_enabled: false })], resultOk: false });
  const outcome = await F.run(io);
  assert.equal(outcome.state, 'claim_refused');
  assert.equal(outcome.reason, 'release_unconfirmed');
  assert.equal(outcome.resultRecorded, false);
  assert.equal(calls.sends.length, 0, 'nothing was sent');
  assert.equal(calls.results.length, 1, 'a release was attempted');
  assert.equal(F.failureMessage(outcome), S.ops_plan_change_release_unconfirmed);
  assert.notEqual(F.failureMessage(outcome), S.ops_plan_change_refused_automation_off, 'an unconfirmed release must not read as complete-by-hand');
});

await check('a release attempt that throws is treated the same as an unconfirmed one: pending, not complete-by-hand', async () => {
  const { io, calls } = harness({ levant: [ok(), ok(), ok({ ...UP, automated_execution_enabled: false })] });
  io.result = async () => { throw new Error('bridge'); };
  const outcome = await F.run(io);
  assert.equal(outcome.reason, 'release_unconfirmed');
  assert.equal(calls.sends.length, 0);
  assert.equal(F.failureMessage(outcome), S.ops_plan_change_release_unconfirmed);
});

await check('the claim is never taken before the confirmation, nor for a request LEVANT already holds', async () => {
  const cancelled = harness({ answers: [false] });
  noWrite(await F.run(cancelled.io), cancelled.calls, 'cancelled');
  assert.equal(cancelled.calls.claims.length, 0, 'a claim was taken before anybody confirmed');

  for (const hold of ['in_progress', 'unresolved', 'scheduled', 'verified']) {
    const held = harness({ levant: [ok({ ...UP, execution: hold })] });
    const outcome = await F.run(held.io);
    noWrite(outcome, held.calls, 'claim_refused');
    assert.equal(held.calls.reads, 0, 'Starlink was read for a request already held');
    assert.equal(held.calls.claims.length, 0);
    assert.equal(outcome.hold, hold);
  }
});

/**
 * The defect this replaces: two tabs, both through their preflight, both
 * reading this browser's key as free, both sending. Two flows race here over
 * ONE fake LEVANT that grants once (the real atomicity is the MySQL test):
 * exactly one write, and the loser is told the request is in progress.
 */
await check('two tabs past their preflight at once: exactly ONE write — the browser key never decides', async () => {
  let holder = null;
  const server = (request) => {
    if (holder) return { state: 'refused', reason: 'plan_change_execution_exists', hold: 'in_progress' };
    holder = request.reference;
    return GRANTED;
  };
  // Both tabs read the local key as free — exactly what let both write before.
  const a = harness({ claim: server, recent: [false, false] });
  const b = harness({ claim: server, recent: [false, false] });
  const [first, second] = await Promise.all([F.run(a.io), F.run(b.io)]);
  const sends = a.calls.sends.length + b.calls.sends.length;
  assert.equal(sends, 1, `${sends} provider writes for one request`);
  assert.deepEqual([first.state, second.state].sort(), ['claim_refused', 'verified']);
  const loser = first.state === 'claim_refused' ? first : second;
  assert.equal(F.failureMessage(loser), 'طلب تغيير الباقة قيد التنفيذ بالفعل.');
});

await check('what can fail is done before the grant: a failed context read takes no claim and sends nothing', async () => {
  const { io, calls } = harness();
  io.recordContext = async () => { throw new Error('logins unreadable'); };
  noWrite(await F.run(io), calls, 'read_failed');
  assert.equal(calls.claims.length, 0, 'a grant was taken that no write could follow');
});

await check('a broken browser store cannot stand in for the claim: no grant, no write; with the grant, the write — once', async () => {
  const denied = harness({ guardFails: true, claim: { state: 'refused', reason: 'plan_change_execution_exists', hold: 'in_progress' } });
  noWrite(await F.run(denied.io), denied.calls, 'claim_refused');
  const granted = harness({ guardFails: true });
  const outcome = await F.run(granted.io);
  assert.equal(outcome.state, 'verified');
  assert.equal(granted.calls.sends.length, 1);
  assert.equal(granted.calls.claims.length, 1);
});

await check('every answer goes back to LEVANT: refused releases, unknown holds, verified closes — and a lost report never re-sends', async () => {
  const refusal = harness({ sent: { reached: true, status: 400, json: { isValid: false, errors: [{ errorCode: 'MFA_PROTECTED_ENDPOINT' }] } } });
  await F.run(refusal.io);
  assert.deepEqual(refusal.calls.results.map((r) => [r.outcome, r.details]), [['refused', { http_status: 400, provider_error_codes: ['MFA_PROTECTED_ENDPOINT'] }]]);

  const lost = harness({ sent: { reached: false, status: null, json: null }, verified: false });
  await F.run(lost.io);
  assert.deepEqual(lost.calls.results.map((r) => r.outcome), ['verification_unknown']);
  assert.ok(lost.order.indexOf('result:verification_unknown') < lost.order.indexOf('followUp'));

  const old = harness({ verified: false });
  await F.run(old.io);
  assert.deepEqual(old.calls.results.map((r) => r.outcome), ['verification_unknown']);

  // LEVANT could not be told: the write is still never sent again, and it is said.
  const unrecorded = harness({ resultOk: false });
  const outcome = await F.run(unrecorded.io);
  assert.equal(unrecorded.calls.sends.length, 1);
  assert.equal(outcome.resultRecorded, false);
});

await check('the guard: a recent change on this line, or one sent from another tab meanwhile, sends nothing', async () => {
  const first = harness({ recent: [true] });
  noWrite(await F.run(first.io), first.calls, 'recent');
  assert.equal(first.calls.levant, 0);
  const meanwhile = harness({ recent: [false, true] });
  noWrite(await F.run(meanwhile.io), meanwhile.calls, 'recent');
});

await check('the Intake request is never completed from here: the flow has no way to, and the sentence says the Operator finishes it', async () => {
  const { io } = harness();
  const members = Object.keys(io).join(' ');
  assert.ok(!/complete|finish|done|intake/i.test(members), members);
  assert.ok(S.ops_plan_change_success.includes('للمشغّل'));
});

await check('the read-back needs BOTH documents: the line on the target with nothing delayed, and the options naming it current', async () => {
  const after = serviceLine(subscription({ productId: UNLIMITED }));
  const afterOptions = options({ current: UNLIMITED });
  assert.deepEqual(P.verify(after, afterOptions, REF, UNLIMITED), { verified: true, scheduled: false, reason: null });
  assert.equal(P.verify(serviceLine(), options(), REF, UNLIMITED).reason, 'not_changed');
  assert.equal(P.verify(serviceLine(subscription({ productId: UNLIMITED, delayedProductId: ROAM_100 })), afterOptions, REF, UNLIMITED).reason, 'still_pending');
  assert.equal(P.verify(after, options({ current: UNLIMITED, pending: { productId: ROAM_100 } }), REF, UNLIMITED).reason, 'still_pending');
  assert.equal(P.verify(after, options({ current: ROAM_100 }), REF, UNLIMITED).reason, 'current_product_mismatch');
  assert.equal(P.verify(after, null, REF, UNLIMITED).reason, 'unreadable');
  assert.equal(P.verify(serviceLine(subscription({ productId: UNLIMITED, subscriptionReferenceId: 'zzzzzz-1' })), afterOptions, REF, UNLIMITED).reason, 'reference_changed');
  assert.equal(P.verifyLine(after, 'wrong-subscription', UNLIMITED).reason, 'reference_changed');
  assert.equal(P.verifyLine({ ...after, service_line_id: 'line-other' }, REF, UNLIMITED, 'immediate', 'line-expected').reason, 'service_line_changed');
  assert.equal(P.verifyLine({ ...after, service_line_id: 'line-expected' }, REF, UNLIMITED, 'immediate', 'line-expected').verified, true);
  assert.equal(P.verifyLine(serviceLine(subscription({ productId: UNLIMITED, active: false })), REF, UNLIMITED).reason, 'not_active');
  // A later read proves it from the line alone.
  assert.equal(P.verifyLine(after, REF, UNLIMITED).verified, true);
  const pendingLine = serviceLine(subscription({ productId: ROAM_100, delayedProductId: UNLIMITED }));
  const pendingOptions = options({ current: ROAM_100, pending: { productId: UNLIMITED } });
  assert.deepEqual(P.verify(pendingLine, pendingOptions, REF, UNLIMITED, 'next_cycle'), { verified: true, scheduled: true, reason: null });
  assert.equal(P.verify(pendingLine, options({ current: ROAM_100 }), REF, UNLIMITED, 'next_cycle').reason, 'not_scheduled');
  assert.equal(P.verifyLine(serviceLine(subscription({ productId: ROAM_100, delayedProductId: UNLIMITED, subscriptionReferenceId: 'wrong-ref' })), REF, UNLIMITED, 'next_cycle').reason, 'reference_changed');
  assert.equal(P.verifyLine(serviceLine(subscription({ productId: ROAM_100, delayedProductId: UNLIMITED, active: false })), REF, UNLIMITED, 'next_cycle').reason, 'not_active');
  assert.equal(P.verifyLine(serviceLine(subscription({ productId: ROAM_100, delayedProductId: RESIDENTIAL })), REF, UNLIMITED, 'next_cycle').reason, 'not_scheduled');
  assert.equal(P.verify(pendingLine, options({ current: ROAM_100, pending: { productId: RESIDENTIAL } }), REF, UNLIMITED, 'next_cycle').reason, 'not_scheduled', 'stale change-options read must not verify a different pending target');
  assert.equal(P.verify(pendingLine, options({ current: RESIDENTIAL, pending: { productId: UNLIMITED } }), REF, UNLIMITED, 'next_cycle').reason, 'current_product_mismatch', 'mixed current-product reads cannot verify a schedule');
});

await check('commercial IDs drive 100 to 200, 200 to unlimited, and unlimited to 50 without allowance inference', async () => {
  const skus = [ROAM_100, 'cy-roam-200-approved', UNLIMITED, 'cy-roam-50-approved'];
  const names = ['باقة 100', 'باقة 200', 'غير محدودة', 'باقة 50'];
  for (let i = 0; i < 3; i++) {
    const request = { reference: 'DYN-' + i, revision: 0, current_plan_id: i + 1, target_plan_id: i + 2,
      current_plan_name: names[i], target_plan_name: names[i + 1], automated_execution_enabled: true,
      commercial_selection: { plan_id: i + 2, plan_change_timing: 'immediate' } };
    const input = { serviceLine: serviceLine(subscription({ productId: skus[i] })),
      changeOptions: options({ current: skus[i], list: [option(skus[i + 1], [now(90, 12)])] }) };
    const classifications = { currentProductId: skus[i], current: null, currentPlanId: i + 1,
      currentSource: 'commercial_mapping', currentPlanName: names[i],
      offered: { [skus[i + 1]]: { package: null, source: 'commercial_mapping', commercial_plan_id: i + 2 } } };
    assert.equal(plan(input, request, classifications).ok, true);
    const h = harness({ reads: [input, input], levant: [ok(request), ok(request)], plans: () => classifications });
    const result = await F.run(h.io);
    assert.equal(result.state, 'verified');
    assert.equal(h.calls.sends.length, 1);
    assert.ok(h.calls.sends[0].path.includes('/product/' + skus[i + 1] + '/update?schedule=false'));
    assert.equal(h.calls.claimProducts[0].eligibility.timing, 'immediate');
    assert.equal(h.calls.reports[0].previousValue, names[i]);
    const wrong = { ...classifications, currentPlanId: 99 };
    refusedWith(plan(input, request, wrong), R.PLAN_CHANGED_SINCE_REQUEST);
    const stale = { ...request, target_plan_id: 99, commercial_selection: { plan_id: 99, plan_change_timing: 'immediate' } };
    const changed = harness({ reads: [input, input], levant: [ok(request), ok(stale)], plans: () => classifications });
    noWrite(await F.run(changed.io), changed.calls, 'request_changed');
    const unapproved = { ...classifications, offered: { [skus[i + 1]]: { package: null, source: 'description', commercial_plan_id: i + 2 } } };
    refusedWith(plan(input, request, unapproved), R.TARGET_NOT_OFFERED);
  }
});

if (failures.length > 0) {
  console.error(`\n${failures.length} plan-change case(s) failed`);
  process.exit(1);
}
console.log(`\n${passed} cases passed`);
