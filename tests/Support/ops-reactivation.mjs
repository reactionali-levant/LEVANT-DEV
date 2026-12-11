/*
 * The reactivation rules, executed rather than read.
 *
 * The fixture is the line captured on 2026-09-27 as a human reactivated it:
 * the subscription ENDED the day before, `active` false and nothing else set,
 * `canChangeService` true, the current product offered back as one variant
 * with nothing due now, a 0 USD demand surcharge. That state — and only that
 * state — may produce a request, and the request is the proven one: the same
 * reference, the same product, `schedule=false`, body `{}`.
 *
 * Every refusal is asserted beside a control that still succeeds, so a module
 * that refused everything could not pass.
 *
 * Called by `UnifiedExtensionPackageTest`, which fails if this exits non-zero.
 *
 * argv: <path to the extension directory>
 */

import { strict as assert } from 'node:assert';
import { pathToFileURL } from 'node:url';
import path from 'node:path';

const dir = process.argv[2];
await import(pathToFileURL(path.join(dir, 'strings.js')).href);
await import(pathToFileURL(path.join(dir, 'ops/line-state.js')).href);
await import(pathToFileURL(path.join(dir, 'ops/reactivation.js')).href);

const X = globalThis.OPS_REACTIVATION;
assert.ok(X, 'reactivation.js did not publish OPS_REACTIVATION');
const R = X.REASONS;

const failures = [];
let passed = 0;

function check(name, fn) {
  try {
    fn();
    passed++;
    console.log(`  ok   ${name}`);
  } catch (e) {
    failures.push(name);
    console.log(`  FAIL ${name}: ${e.message}`);
  }
}

const REF = 'afd84301-5c2e-4f7a-9d1b-2a6c0e9f4b11';
const UNLIMITED = 'cy-consumer-subscription-mini-mobile-regional-increased-0526';
const ROAM_100 = 'cy-consumer-subscription-roam-100-0526';
const NOW = Date.parse('2026-09-27T11:30:00Z');

const subscription = (overrides = {}) => ({
  subscriptionReferenceId: REF,
  productId: UNLIMITED,
  productDescription: 'التجوال - غير محدود',
  delayedProductId: null,
  delayedDataPoolId: null,
  dataPoolId: null,
  consumeFromPool: false,
  startDate: '2026-01-26T09:14:02',
  endDate: '2026-09-26T00:00:00',
  active: false,
  canChangeService: true,
  canResumeService: false,
  pendingActivation: false,
  isPaused: false,
  isSuspended: false,
  isStandby: false,
  isStandbyPending: false,
  ...overrides,
});

const serviceLine = (sub = subscription()) => ({
  content: {
    accountReferenceId: 'ACC-DF-1111000-46',
    subscription: sub,
    userTerminals: [],
  },
});

const variant = (overrides = {}) => ({
  effectiveTimestamp: null,
  immediateCharges: [],
  recurringCharges: [{
    effectiveTimestamp: '2026-10-26T00:00:00',
    amount: 95,
    isoCurrencyCode: 'EUR',
    productId: UNLIMITED,
    productType: 1,
    transactionType: 1,
  }],
  oneTimeAmount: 0,
  recurringAmount: 95,
  dataBlocks: [],
  unusedDataAmount: null,
  ...overrides,
});

const option = (productId, variants = [variant()], response = {}) => ({
  productResponse: { productId, price: 95, customerFacingPrice: 95, orderButton: 'Roam - Unlimited<br>', ...response },
  variants,
});

const changeOptions = (overrides = {}) => ({
  content: {
    currentProduct: {
      productId: UNLIMITED,
      price: 95,
      proratedPrice: 0,
      isoCurrencyCode: 'EUR',
      isStandby: false,
      deprecatedInFavorOfProductReferenceId: null,
      dataBlockProductIds: null,
    },
    pendingProduct: null,
    changeOptions: [
      option('cy-consumer-subscription-residential-lite-0526'),
      option(ROAM_100),
      option(UNLIMITED),
      option('cy-standby-mode'),
    ],
    ...overrides,
  },
});

const demandSurcharge = (value = 0, valid = true) => ({
  content: { price: { value, currencyCode: { isoString: 'USD' } }, productId: null },
  errors: [], warnings: [], information: [], isValid: valid,
});

const paymentMethod = { content: { type: 'card', paymentMethodStatus: 1 } };

const input = (overrides = {}) => ({
  serviceLine: serviceLine(),
  changeOptions: changeOptions(),
  demandSurcharge: demandSurcharge(),
  paymentMethod,
  paymentMethodFailed: false,
  now: NOW,
  ...overrides,
});

const refusedWith = (result, reason) => {
  assert.equal(result.ok, false, 'expected a refusal');
  assert.ok(result.reasons.includes(reason), `expected ${reason}, got ${result.reasons.join(',')}`);
};

// ---- 1. the proven case -----------------------------------------------------------

check('the proven ended line is allowed, on its own product, at the proven price', () => {
  const result = X.evaluate(input());
  assert.equal(result.ok, true, JSON.stringify(result.reasons));
  assert.deepEqual(result.plan, {
    path: 'ended_line',
    subscriptionReferenceId: REF,
    productId: UNLIMITED,
    planName: 'التجوال - غير محدود',
    endedOn: '2026-09-26',
    recurring: { amount: 95, currency: 'EUR', effectiveDate: '2026-10-26' },
    dueNow: { amount: 0, currency: 'EUR', charges: [], credits: [] },
    surcharge: { amount: 0, currency: 'USD' },
  });
});

check('the request is the proven one: same reference, same product, schedule=false, body {}', () => {
  const plan = X.evaluate(input()).plan;
  assert.deepEqual(X.buildUpdateRequest(plan.subscriptionReferenceId, plan.productId), {
    path: `/api/webagg/v1/public/subscriptions/line/${REF}/product/${UNLIMITED}/update?schedule=false`,
    body: '{}',
  });
  assert.deepEqual(X.buildPlanChangeUpdateRequest(REF, UNLIMITED, 'next_cycle'), {
    path: `/api/webagg/v1/public/subscriptions/line/${REF}/product/${UNLIMITED}/update?schedule=true`,
    body: '{}',
  });
  assert.equal(X.buildPlanChangeUpdateRequest(REF, UNLIMITED, 'unknown'), null);
});

check('the product is the line\'s own even when Starlink offers others', () => {
  const plan = X.evaluate(input()).plan;
  assert.equal(plan.productId, UNLIMITED);
  assert.notEqual(plan.productId, ROAM_100);
});

// ---- 2. every other state is refused ------------------------------------------------

const REFUSALS = [
  ['an active line', { active: true }, R.ALREADY_ACTIVE],
  ['a paused line', { isPaused: true }, R.PAUSED],
  ['a suspended line', { isSuspended: true }, R.SUSPENDED],
  ['a standby line', { isStandby: true }, R.STANDBY],
  ['a line becoming standby', { isStandbyPending: true }, R.STANDBY],
  ['a line pending activation', { pendingActivation: true }, R.PENDING_ACTIVATION],
  ['a resumable line (the unproven resume path)', { canResumeService: true }, R.RESUME_PATH],
  ['canChangeService false', { canChangeService: false }, R.CANNOT_CHANGE],
  ['a line in a data pool', { dataPoolId: 'pool-1' }, R.DATA_POOL],
  // This row was `{ consumeFromPool: true }` until 0.8.1. The flag alone is
  // not a pool — a live ended line carried it with no pool ID and was wrongly
  // refused (section 11) — so the refusal is now a pool delayed onto the line.
  ['a pool delayed onto the line', { delayedDataPoolId: 'pool-2' }, R.DATA_POOL],
  ['a delayed plan change', { delayedProductId: ROAM_100 }, R.DELAYED_PRODUCT],
  ['no end date', { endDate: null }, R.NOT_ENDED],
  ['an end date still ahead', { endDate: '2026-10-26T00:00:00' }, R.NOT_ENDED],
  ['a missing reference', { subscriptionReferenceId: null }, R.NO_REFERENCE],
  ['a reference that could name a path', { subscriptionReferenceId: '../../accounts' }, R.NO_REFERENCE],
  ['a missing product', { productId: null }, R.NO_PRODUCT],
  ['an unreadable active flag', { active: undefined }, R.STATE_UNREADABLE],
  ['an unreadable pause flag', { isPaused: null }, R.STATE_UNREADABLE],
];

for (const [name, overrides, reason] of REFUSALS) {
  check(`refused: ${name}`, () => {
    refusedWith(X.evaluate(input({ serviceLine: serviceLine(subscription(overrides)) })), reason);
  });
}

check('refused: no subscription at all', () => {
  refusedWith(X.evaluate(input({ serviceLine: { content: {} } })), R.NO_SUBSCRIPTION);
});

check('refused: the product is not in change-options — and Standby is named as the way on', () => {
  const options = changeOptions({ changeOptions: [option(ROAM_100)] });
  const result = X.evaluate(input({ changeOptions: options }));
  refusedWith(result, R.NOT_OFFERED);
  assert.equal(result.standbyWouldHelp, true);
  // The control: a refusal Standby cannot clear does not suggest it.
  assert.equal(X.evaluate(input({ serviceLine: serviceLine(subscription({ isPaused: true })) })).standbyWouldHelp, false);
});

check('refused: Starlink says the current product is another one', () => {
  const options = changeOptions();
  options.content.currentProduct.productId = ROAM_100;
  refusedWith(X.evaluate(input({ changeOptions: options })), R.CURRENT_PRODUCT_MISMATCH);
});

check('refused: a pending product', () => {
  refusedWith(X.evaluate(input({ changeOptions: changeOptions({ pendingProduct: { productId: ROAM_100 } }) })), R.PENDING_PRODUCT);
});

check('refused: a deprecated product', () => {
  const options = changeOptions();
  options.content.currentProduct.deprecatedInFavorOfProductReferenceId = 'cy-new';
  refusedWith(X.evaluate(input({ changeOptions: options })), R.PRODUCT_DEPRECATED);
});

check('refused: two variants (which one would be sent is a guess)', () => {
  const options = changeOptions({ changeOptions: [option(UNLIMITED, [variant(), variant()])] });
  refusedWith(X.evaluate(input({ changeOptions: options })), R.UNSUPPORTED_OPTION);
});

check('refused: an option that needs data blocks in its body', () => {
  const options = changeOptions({ changeOptions: [option(UNLIMITED, [variant({ dataBlocks: [{ productId: 'db-1' }] })])] });
  refusedWith(X.evaluate(input({ changeOptions: options })), R.UNSUPPORTED_OPTION);
});

check('refused: an option tied to a data pool', () => {
  const options = changeOptions({ changeOptions: [option(UNLIMITED, [variant()], { dataPoolId: 'pool-1' })] });
  refusedWith(X.evaluate(input({ changeOptions: options })), R.UNSUPPORTED_OPTION);
});

check('refused: the product offered twice', () => {
  const options = changeOptions({ changeOptions: [option(UNLIMITED), option(UNLIMITED)] });
  refusedWith(X.evaluate(input({ changeOptions: options })), R.UNSUPPORTED_OPTION);
});

check('refused: a scheduled variant is not an immediate reactivation', () => {
  const options = changeOptions({ changeOptions: [option(UNLIMITED, [variant({ effectiveTimestamp: '2026-10-26T00:00:00' })])] });
  refusedWith(X.evaluate(input({ changeOptions: options })), R.SCHEDULED_OPTION);
});

check('refused: change-options unreadable', () => {
  refusedWith(X.evaluate(input({ changeOptions: { content: null } })), R.OPTIONS_UNREADABLE);
});

// ---- 3. pricing that cannot be shown is a stop ---------------------------------------

check('refused: no recurring amount', () => {
  const options = changeOptions({ changeOptions: [option(UNLIMITED, [variant({ recurringAmount: null })])] });
  refusedWith(X.evaluate(input({ changeOptions: options })), R.PRICING_UNREADABLE);
});

check('refused: an immediate charge with no readable amount', () => {
  const options = changeOptions({ changeOptions: [option(UNLIMITED, [variant({ immediateCharges: [{ amount: 'ten', isoCurrencyCode: 'EUR' }] })])] });
  refusedWith(X.evaluate(input({ changeOptions: options })), R.PRICING_UNREADABLE);
});

check('refused: the demand surcharge was not read', () => {
  refusedWith(X.evaluate(input({ demandSurcharge: null })), R.SURCHARGE_UNREADABLE);
});

check('refused: the demand surcharge answered invalid', () => {
  refusedWith(X.evaluate(input({ demandSurcharge: demandSurcharge(0, false) })), R.SURCHARGE_UNREADABLE);
});

check('a charge due now is the provider\'s own net, with its line shown', () => {
  const options = changeOptions({ changeOptions: [option(UNLIMITED, [variant({
    immediateCharges: [{ amount: 12.5, isoCurrencyCode: 'EUR', transactionType: 0 }],
    oneTimeAmount: 12.5,
  })])] });
  assert.deepEqual(X.evaluate(input({ changeOptions: options })).plan.dueNow, { amount: 12.5, currency: 'EUR', charges: [12.5], credits: [] });
});

check('refused: the net due now disagrees with its own lines', () => {
  // This used to show the larger of the two. A price that contradicts itself
  // is not one to confirm.
  const options = changeOptions({ changeOptions: [option(UNLIMITED, [variant({
    immediateCharges: [{ amount: 12.5, isoCurrencyCode: 'EUR', transactionType: 0 }],
    oneTimeAmount: 10,
  })])] });
  refusedWith(X.evaluate(input({ changeOptions: options })), R.PRICING_UNREADABLE);
});

check('refused: something is due now and no payment method was read', () => {
  const options = changeOptions({ changeOptions: [option(UNLIMITED, [variant({
    immediateCharges: [{ amount: 20, isoCurrencyCode: 'EUR', transactionType: 0 }], oneTimeAmount: 20,
  })])] });
  refusedWith(X.evaluate(input({ changeOptions: options, paymentMethod: null, paymentMethodFailed: true })), R.NO_PAYMENT_METHOD);
  // The control: the same charge with a payment method on file proceeds.
  assert.equal(X.evaluate(input({ changeOptions: options })).ok, true);
});

check('a surcharge due now also needs a payment method', () => {
  refusedWith(X.evaluate(input({ demandSurcharge: demandSurcharge(5), paymentMethod: { content: {} } })), R.NO_PAYMENT_METHOD);
});

check('nothing due now: the payment method is not a condition', () => {
  assert.equal(X.evaluate(input({ paymentMethod: null, paymentMethodFailed: true })).ok, true);
});

// ---- 4. the option picker is reusable, and only reactivation uses it ----------------

check('selectOption prices another offered product without evaluate ever choosing it', () => {
  const other = X.selectOption(changeOptions(), ROAM_100);
  assert.equal(other.ok, true);
  assert.equal(other.recurring.amount, 95);
  assert.equal(X.selectOption(changeOptions(), 'cy-not-offered').reason, R.NOT_OFFERED);
});

// ---- 5. the request builder takes nothing else ----------------------------------------

check('the builder refuses a reference or product that is not an identifier', () => {
  assert.equal(X.buildUpdateRequest('a/b', UNLIMITED), null);
  assert.equal(X.buildUpdateRequest(REF, 'CY-UPPER'), null);
  assert.equal(X.buildUpdateRequest(REF, UNLIMITED + '?schedule=true'), null);
  assert.equal(X.buildUpdateRequest(null, UNLIMITED), null);
});

// ---- 6. success is all three: 200, isValid, no errors -----------------------------------

const PROVEN_ANSWER = { errors: [], warnings: [], information: [], isValid: true };

check('the proven answer is accepted', () => {
  assert.deepEqual(X.interpretUpdateResponse(200, PROVEN_ANSWER), { accepted: true, errorCodes: [] });
});

check('anything short of all three is not', () => {
  assert.equal(X.interpretUpdateResponse(200, { ...PROVEN_ANSWER, isValid: false }).accepted, false);
  assert.equal(X.interpretUpdateResponse(200, { ...PROVEN_ANSWER, errors: [{ errorCode: 'X' }] }).accepted, false);
  assert.equal(X.interpretUpdateResponse(201, PROVEN_ANSWER).accepted, false);
  assert.equal(X.interpretUpdateResponse(500, PROVEN_ANSWER).accepted, false);
  assert.equal(X.interpretUpdateResponse(200, null).accepted, false);
  assert.equal(X.interpretUpdateResponse(200, { isValid: true }).accepted, false);
});

check('error codes are short codes, never messages', () => {
  const codes = X.interpretUpdateResponse(400, {
    errors: [{ errorCode: 'MFA_PROTECTED_ENDPOINT', message: 'secret text' }, { code: 'has spaces in it' }, { errorCode: 'X'.repeat(80) }],
    isValid: false,
  }).errorCodes;
  assert.deepEqual(codes, ['MFA_PROTECTED_ENDPOINT']);
});

// ---- 7. the read-back ----------------------------------------------------------------

const after = (overrides = {}) => serviceLine(subscription({
  active: true, endDate: null, startDate: '2026-09-27T11:31:55', ...overrides,
}));

check('the proven after-state verifies', () => {
  assert.deepEqual(X.verify(after(), REF, UNLIMITED), { verified: true, reason: null });
});

check('still inactive, still ending, another product or another reference does not', () => {
  assert.equal(X.verify(after({ active: false }), REF, UNLIMITED).verified, false);
  assert.equal(X.verify(after({ endDate: '2026-10-26T00:00:00' }), REF, UNLIMITED).verified, false);
  assert.equal(X.verify(after({ productId: ROAM_100 }), REF, UNLIMITED).verified, false);
  assert.equal(X.verify(after({ subscriptionReferenceId: 'other-ref-000' }), REF, UNLIMITED).verified, false);
  assert.equal(X.verify({ content: null }, REF, UNLIMITED).reason, 'unreadable');
});

// ---- 8. path 2: from Standby, as captured -----------------------------------------

/*
 * The Standby line captured on 2026-09-27: product cy-standby-mode, active,
 * isStandby, every normal plan offered with TWO variants — next billing date
 * (nothing now) and from now (a charge and a negative credit). The human chose
 * Unlimited, from now; the one write was the product update, schedule=false.
 */
const standbySub = (overrides = {}) => subscription({
  productId: 'cy-standby-mode', productDescription: 'وضع الاستعداد',
  active: true, endDate: null, isStandby: true, isStandbyPending: false,
  canResumeService: false, consumeFromPool: true, dataPoolId: null, ...overrides,
});

const twoVariants = (monthly, charge, credit) => [
  variant({ effectiveTimestamp: '2026-10-26T00:00:00+00:00', immediateCharges: [], oneTimeAmount: 0, recurringAmount: monthly,
    recurringCharges: [{ effectiveTimestamp: '2026-10-26T00:00:00+00:00', amount: monthly, isoCurrencyCode: 'EUR', productType: 0, transactionType: 0 }] }),
  variant({ effectiveTimestamp: null, recurringAmount: monthly,
    immediateCharges: [
      { amount: charge, isoCurrencyCode: 'EUR', productType: 0, transactionType: 0, effectiveTimestamp: null },
      { amount: -credit, isoCurrencyCode: 'EUR', productType: 0, transactionType: 2, effectiveTimestamp: null },
    ],
    oneTimeAmount: Math.round((charge - credit) * 100) / 100,
    recurringCharges: [{ effectiveTimestamp: '2026-10-26T00:00:00+00:00', amount: monthly, isoCurrencyCode: 'EUR', productType: 0, transactionType: 0 }] }),
];

const standbyOptions = (overrides = {}) => ({
  content: {
    currentProduct: { productId: 'cy-standby-mode', price: 8.4, proratedPrice: 3.9, isoCurrencyCode: 'EUR', isStandby: true, deprecatedInFavorOfProductReferenceId: null },
    pendingProduct: null,
    changeOptions: [
      option('cy-consumer-subscription-residential-lite-0526', twoVariants(40, 32.36, 9.71)),
      option(ROAM_100, twoVariants(45, 37.11, 11.13)),
      option(UNLIMITED, twoVariants(95, 84.54, 25.36)),
      option('cy-consumer-subscription-0526', twoVariants(55, 46.59, 13.98)),
    ],
    ...overrides,
  },
});

/**
 * LEVANT's answer for the page (account-context): the package it RECORDED for
 * the account, and the package each offered product is — named by the
 * server's `ProviderPlanValue`, which never names Residential or Standby.
 */
const OFFERED_CY = {
  'cy-consumer-subscription-residential-lite-0526': null,
  [ROAM_100]: '100gb',
  [UNLIMITED]: 'unlimited',
  'cy-consumer-subscription-0526': null,
};
/**
 * The server's answer per product is `{package, source}` (0.10.8). In these
 * fixtures a bare package means a KNOWN id — the source a write needs — and
 * null means no plan; a case about Starlink's words passes `described()`.
 */
const known = (pkg) => ({ package: pkg, source: 'known_product_id' });
const described = (pkg) => ({ package: pkg, source: 'description' });
const asServer = (offered) => Object.fromEntries(Object.entries(offered).map(([id, plan]) => [
  id, plan && typeof plan === 'object' ? plan : plan ? known(plan) : { package: null, source: 'unknown' },
]));
const levant = (stored = 'unlimited', offered = OFFERED_CY, more = {}) => ({ stored, offered: asServer(offered), visible: true, sameDevice: true, ...more });

const standbyInput = (overrides = {}) => input({ serviceLine: serviceLine(standbySub()), changeOptions: standbyOptions(), packages: levant(), ...overrides });

check('the captured Standby line comes back on the package LEVANT recorded, and only that', () => {
  const result = X.evaluateStandby(standbyInput());
  assert.equal(result.ok, true, JSON.stringify(result.reasons));
  assert.deepEqual(result.line, { path: 'standby', subscriptionReferenceId: REF, productId: 'cy-standby-mode' });
  assert.deepEqual(result.targets.map((t) => t.productId), [UNLIMITED]);
  assert.equal(result.target.package, 'unlimited');
  assert.equal(result.storedPackage, 'unlimited');
  // LEVANT recorded 100 GB: 100 GB, whatever else is offered.
  const hundred = X.evaluateStandby(standbyInput({ packages: levant('100gb') }));
  assert.deepEqual([hundred.target.productId, hundred.target.package], [ROAM_100, '100gb']);
});

check('Unlimited from now: 84.54 charged, 25.36 credited, 59.18 due now, 95 a month from 26 October', () => {
  const unlimited = X.evaluateStandby(standbyInput()).targets.find((t) => t.productId === UNLIMITED);
  assert.deepEqual(unlimited.dueNow, { amount: 59.18, currency: 'EUR', charges: [84.54], credits: [-25.36] });
  assert.deepEqual(unlimited.recurring, { amount: 95, currency: 'EUR', effectiveDate: '2026-10-26' });
  assert.deepEqual(unlimited.surcharge, { amount: 0, currency: 'USD' });
});

check('the next-billing-date variant is never the one chosen', () => {
  const selected = X.selectOption(standbyOptions(), UNLIMITED, { singleVariant: false });
  assert.equal(selected.ok, true);
  assert.equal(selected.variant.effectiveTimestamp, null);
});

check('the request for the chosen plan is the proven one: schedule=false, body {}', () => {
  assert.deepEqual(X.buildUpdateRequest(REF, UNLIMITED), {
    path: `/api/webagg/v1/public/subscriptions/line/${REF}/product/${UNLIMITED}/update?schedule=false`,
    body: '{}',
  });
});

check('an ordinary Standby line with consumeFromPool and no pool is allowed', () => {
  // The control for the pool refusal below: the captured line had exactly this.
  assert.equal(X.evaluateStandby(standbyInput()).ok, true);
});

const STANDBY_REFUSALS = [
  ['not in Standby', { isStandby: false }, R.NOT_STANDBY],
  ['on a normal product', { productId: UNLIMITED }, R.CURRENT_PRODUCT_MISMATCH],
  ['Standby still pending', { isStandbyPending: true }, R.STANDBY_PENDING],
  ['an unreadable pending flag', { isStandbyPending: null }, R.STATE_UNREADABLE],
  ['Standby but not active', { active: false }, R.STANDBY_NOT_ACTIVE],
  ['paused', { isPaused: true }, R.PAUSED],
  ['suspended', { isSuspended: true }, R.SUSPENDED],
  ['canChangeService false', { canChangeService: false }, R.CANNOT_CHANGE],
  ['a data pool', { dataPoolId: 'pool-1' }, R.DATA_POOL],
  ['a delayed product', { delayedProductId: UNLIMITED }, R.DELAYED_PRODUCT],
  ['no reference', { subscriptionReferenceId: null }, R.NO_REFERENCE],
];

for (const [name, overrides, reason] of STANDBY_REFUSALS) {
  check(`Standby refused: ${name}`, () => {
    refusedWith(X.evaluateStandby(standbyInput({ serviceLine: serviceLine(standbySub(overrides)) })), reason);
  });
}

check('Standby refused: a pending product', () => {
  refusedWith(X.evaluateStandby(standbyInput({ changeOptions: standbyOptions({ pendingProduct: { productId: UNLIMITED } }) })), R.PENDING_PRODUCT);
});

check('Standby refused: no product of LEVANT\'s package is offered', () => {
  const options = standbyOptions({ changeOptions: [option('cy-consumer-subscription-residential-lite-0526', twoVariants(40, 32.36, 9.71))] });
  refusedWith(X.evaluateStandby(standbyInput({ changeOptions: options })), R.PACKAGE_NOT_OFFERED);
  // The other package IS offered: still refused — never a silent switch.
  const onlyUnlimited = standbyOptions({ changeOptions: [option(UNLIMITED, twoVariants(95, 84.54, 25.36))] });
  refusedWith(X.evaluateStandby(standbyInput({ changeOptions: onlyUnlimited, packages: levant('100gb') })), R.PACKAGE_NOT_OFFERED);
});

check('an unknown plan is never a target, even when offered', () => {
  const targets = X.evaluateStandby(standbyInput()).targets.map((t) => t.productId);
  assert.ok(!targets.includes('cy-consumer-subscription-0526'));
  assert.ok(!targets.includes('cy-standby-mode'));
});

check('a plan with no from-now variant is left out, and alone it is refused', () => {
  const scheduledOnly = [twoVariants(95, 84.54, 25.36)[0]];
  const result = X.evaluateStandby(standbyInput({ changeOptions: standbyOptions({ changeOptions: [option(UNLIMITED, scheduledOnly)] }) }));
  refusedWith(result, R.NO_IMMEDIATE_VARIANT);
});

check('two from-now variants are ambiguous and refused', () => {
  const both = twoVariants(95, 84.54, 25.36);
  const result = X.evaluateStandby(standbyInput({ changeOptions: standbyOptions({ changeOptions: [option(UNLIMITED, [both[1], both[1]])] }) }));
  refusedWith(result, R.AMBIGUOUS_IMMEDIATE_VARIANT);
});

check('a from-now variant that needs data blocks is refused', () => {
  const v = twoVariants(95, 84.54, 25.36);
  v[1].dataBlocks = [{ productId: 'db-1', count: 1 }];
  refusedWith(X.evaluateStandby(standbyInput({ changeOptions: standbyOptions({ changeOptions: [option(UNLIMITED, v)] }) })), R.UNSUPPORTED_OPTION);
});

check('a credit that is not a credit line, or a charge marked as one, is not understood and refused', () => {
  const positiveCredit = twoVariants(95, 84.54, 25.36);
  positiveCredit[1].immediateCharges[1].amount = 25.36;
  positiveCredit[1].oneTimeAmount = 109.9;
  refusedWith(X.evaluateStandby(standbyInput({ changeOptions: standbyOptions({ changeOptions: [option(UNLIMITED, positiveCredit)] }) })), R.PRICING_UNREADABLE);

  const unmarked = twoVariants(95, 84.54, 25.36);
  unmarked[1].immediateCharges[1].transactionType = 0;
  refusedWith(X.evaluateStandby(standbyInput({ changeOptions: standbyOptions({ changeOptions: [option(UNLIMITED, unmarked)] }) })), R.PRICING_UNREADABLE);
});

check('a net due now below zero is a structure not seen, and refused', () => {
  const net = twoVariants(95, 10, 25);
  assert.equal(net[1].oneTimeAmount, -15);
  refusedWith(X.evaluateStandby(standbyInput({ changeOptions: standbyOptions({ changeOptions: [option(UNLIMITED, net)] }) })), R.PRICING_UNREADABLE);
});

check('a net that disagrees with charge minus credit is refused', () => {
  const off = twoVariants(95, 84.54, 25.36);
  off[1].oneTimeAmount = 84.54;
  refusedWith(X.evaluateStandby(standbyInput({ changeOptions: standbyOptions({ changeOptions: [option(UNLIMITED, off)] }) })), R.PRICING_UNREADABLE);
});

check('something due now with no payment method leaves the plan out', () => {
  const result = X.evaluateStandby(standbyInput({ paymentMethod: null, paymentMethodFailed: true }));
  refusedWith(result, R.NO_PAYMENT_METHOD);
});

check('the Standby read-back must leave Standby, end nothing, and land the chosen plan', () => {
  const back = (o = {}) => serviceLine(standbySub({ productId: UNLIMITED, isStandby: false, active: true, endDate: null, ...o }));
  assert.deepEqual(X.verify(back(), REF, UNLIMITED, { fromStandby: true }), { verified: true, reason: null });
  assert.equal(X.verify(serviceLine(standbySub()), REF, UNLIMITED, { fromStandby: true }).reason, 'still_standby');
  assert.equal(X.verify(back({ isStandby: undefined }), REF, UNLIMITED, { fromStandby: true }).reason, 'still_standby');
  assert.equal(X.verify(back({ productId: ROAM_100 }), REF, UNLIMITED, { fromStandby: true }).reason, 'product_changed');
  assert.equal(X.verify(back({ endDate: '2026-10-26T00:00:00' }), REF, UNLIMITED, { fromStandby: true }).reason, 'still_ending');
});

check('a Standby line is the classifier\'s: the flag, or its own current product saying so — never a product id', () => {
  assert.equal(X.isStandbyLine(serviceLine(standbySub())), true);
  // Flag false, product id alone: nothing (this was "Standby by the product").
  assert.equal(X.isStandbyLine(serviceLine(standbySub({ isStandby: false }))), false);
  // Flag false, its own product saying Standby: a contradiction, not Standby.
  assert.equal(X.isStandbyLine(serviceLine(standbySub({ isStandby: false })), standbyOptions()), false);
  // Flag not read, its own product saying Standby: Standby.
  assert.equal(X.isStandbyLine(serviceLine(standbySub({ isStandby: undefined })), standbyOptions()), true);
  // On the way in is the Standby path too — refused there as pending.
  assert.equal(X.isStandbyLine(serviceLine(standbySub({ isStandby: false, isStandbyPending: true }))), true);
  assert.equal(X.isStandbyLine(serviceLine(subscription())), false);
});

// ---- 8b. M1696 (2026-10-04): another catalogue's Standby, LEVANT's package ----------

/*
 * Read live, read-only: M1696's account is on Starlink's `gr-` catalogue. In
 * Standby its line sat on `gr-standby-mode` with `isStandby` true, and the
 * panel said «وضع الاستعداد» — while the reactivation demanded the id
 * `cy-standby-mode` and refused «الخط ليس في وضع الاستعداد». The offers are
 * the ones read: 100 GB now/later at 45, Unlimited now-only at 95,
 * Residential, two terminal fees, and Standby itself (later only, 10).
 */
const GR_STANDBY = 'gr-standby-mode';
const GR_100 = 'gr-consumer-subscription-roam-100-0526';
const GR_UNLIMITED = 'gr-consumer-subscription-mini-mobile-regional-increased-0526';
const nowOnly = (monthly, charge, credit) => [twoVariants(monthly, charge, credit)[1]];
const grSub = (overrides = {}) => standbySub({ productId: GR_STANDBY, ...overrides });
const grOptions = (overrides = {}) => standbyOptions({
  currentProduct: { productId: GR_STANDBY, price: 10, proratedPrice: 3, isoCurrencyCode: 'EUR', isStandby: true, deprecatedInFavorOfProductReferenceId: null },
  changeOptions: [
    option(GR_100, twoVariants(45, 37.11, 11.13), { description: 'التجوال - 100 غيغابايت' }),
    option('gr-consumer-subscription-residential-100-mbps-0526', twoVariants(35, 30, 9), { description: 'المنازل بسرعة 100 ميغابت في الثانية' }),
    option(GR_UNLIMITED, nowOnly(95, 84.54, 25.36), { description: 'التجوال - غير محدود' }),
    option('gr-consumer-subscription-residential-max-0526', twoVariants(65, 50, 15)),
    option('gr-consumer-local-priority-terminal-access-fee', twoVariants(20, 15, 5)),
    option('gr-consumer-global-priority-terminal-access-fee', twoVariants(160, 120, 40)),
    option(GR_STANDBY, [twoVariants(10, 8, 2)[0]], { isStandby: true }),
  ],
  ...overrides,
});
/** What the server's ProviderPlanValue answers for those offers (OperationsAccountContextTest pins it). */
const GR_OFFERED = {
  [GR_100]: '100gb',
  'gr-consumer-subscription-residential-100-mbps-0526': null,
  [GR_UNLIMITED]: 'unlimited',
  'gr-consumer-subscription-residential-max-0526': null,
  'gr-consumer-local-priority-terminal-access-fee': null,
  'gr-consumer-global-priority-terminal-access-fee': null,
};
const stateChangedWith = (result, reason) => {
  assert.equal(result.ok, false);
  assert.equal(result.kind, 'state_changed');
  assert.ok(result.reasons.includes(reason), `expected ${reason}, got ${JSON.stringify(result.reasons)}`);
};
const grInput = (overrides = {}) => input({ serviceLine: serviceLine(grSub()), changeOptions: grOptions(), packages: levant('unlimited', GR_OFFERED), ...overrides });

check('M1696: a gr- Standby line IS in Standby — the old id check refused it, the classifier does not', () => {
  // The old rule, literally: `sub.productId !== 'cy-standby-mode' || ...` → NOT_STANDBY.
  assert.notEqual(grSub().productId, 'cy-standby-mode', 'the fixture is not the case the old code refused');
  assert.equal('STANDBY_PRODUCT_ID' in X, false, 'a Standby product id came back as an authority');
  assert.equal(X.isStandbyLine(serviceLine(grSub()), grOptions()), true);
  const result = X.evaluateStandby(grInput());
  assert.equal(result.ok, true, JSON.stringify(result.reasons));
  assert.ok(!(result.reasons || []).includes(R.NOT_STANDBY));
  assert.equal(result.line.productId, GR_STANDBY);
});

check('M1696: Unlimited in LEVANT comes back Unlimited, on the one now-only product — at its own price', () => {
  const result = X.evaluateStandby(grInput());
  assert.deepEqual([result.target.productId, result.target.package, result.target.planName], [GR_UNLIMITED, 'unlimited', 'التجوال - غير محدود']);
  assert.deepEqual(result.target.recurring.amount, 95);
  assert.equal(result.target.dueNow.amount, 59.18);
  const pre = X.preflight({ path: 'standby', accountReferenceId: 'ACC-DF-1111000-46', subscriptionReferenceId: REF, productId: GR_UNLIMITED, confirmed: result.target }, grInput(), NOW);
  assert.equal(pre.ok, true, JSON.stringify(pre));
  assert.deepEqual(pre.request, X.buildUpdateRequest(REF, GR_UNLIMITED));
});

check('M1696: 100 GB in LEVANT comes back 100 GB — the from-now variant of the two, never the next billing date', () => {
  const result = X.evaluateStandby(grInput({ packages: levant('100gb', GR_OFFERED) }));
  assert.equal(result.target.productId, GR_100);
  assert.equal(result.target.dueNow.amount, 25.98);
  assert.equal(result.target.recurring.effectiveDate, '2026-10-26');
  assert.ok(!JSON.stringify(result.target).includes('schedule=true'));
});

check('another dish under the same login: its record\'s package is not this line\'s — refused', () => {
  // The login names account N; this line's dish is not the one N's record
  // describes (device_comparison.physical_match false). N's package is N's.
  const other = X.evaluateStandby(grInput({ packages: levant('unlimited', GR_OFFERED, { sameDevice: false }) }));
  assert.deepEqual(other.reasons, [R.DEVICE_NOT_RECORDED]);
  // A reader outside the record, and LEVANT's definite "not this account": each said as itself.
  assert.deepEqual(X.evaluateStandby(grInput({ packages: levant(null, GR_OFFERED, { visible: false, sameDevice: false }) })).reasons, [R.LEVANT_RECORD_HIDDEN]);
  assert.deepEqual(X.evaluateStandby(grInput({ packages: { unmatched: true } })).reasons, [R.LEVANT_ACCOUNT_UNMATCHED]);
  assert.equal(X.evaluateStandby(grInput()).ok, true, 'the control: the recorded dish, visible');
});

check('no recorded package, or no answer from LEVANT, is a refusal — never a guess', () => {
  refusedWith(X.evaluateStandby(grInput({ packages: levant(null, GR_OFFERED) })), R.STORED_PACKAGE_UNKNOWN);
  refusedWith(X.evaluateStandby(grInput({ packages: levant('130', GR_OFFERED) })), R.STORED_PACKAGE_UNKNOWN);
  refusedWith(X.evaluateStandby(grInput({ packages: null })), R.LEVANT_PLAN_UNAVAILABLE);
  refusedWith(X.evaluateStandby(grInput({ packages: { stored: 'unlimited' } })), R.LEVANT_PLAN_UNAVAILABLE);
});

check('two offered products of LEVANT\'s package are ambiguous, and refused', () => {
  const twice = grOptions({ changeOptions: [
    option(GR_UNLIMITED, nowOnly(95, 84.54, 25.36)),
    option('gr-consumer-subscription-roam-unlimited-0626', nowOnly(99, 80, 20)),
  ] });
  refusedWith(X.evaluateStandby(grInput({ changeOptions: twice, packages: levant('unlimited', { ...GR_OFFERED, 'gr-consumer-subscription-roam-unlimited-0626': 'unlimited' }) })), R.AMBIGUOUS_TARGET);
});

check('Residential, a fee and Standby are never a target — whatever a name might suggest', () => {
  // Only LEVANT's naming counts, and it names none of them; a product it did not name is not a candidate.
  const noNames = levant('unlimited', { [GR_100]: '100gb' });
  refusedWith(X.evaluateStandby(grInput({ packages: noNames })), R.PACKAGE_NOT_OFFERED);
  // Even a Standby product LEVANT were to name is skipped by its own flag —
  // one that is not the line's own, so nothing else excludes it.
  const otherStandby = 'gr-standby-mode-0626';
  const standbyNamed = levant('unlimited', { [otherStandby]: 'unlimited' });
  const only = grOptions({ changeOptions: [option(otherStandby, nowOnly(10, 8, 2), { isStandby: true })] });
  refusedWith(X.evaluateStandby(grInput({ changeOptions: only, packages: standbyNamed })), R.PACKAGE_NOT_OFFERED);
  const control = grOptions({ changeOptions: [option(otherStandby, nowOnly(10, 8, 2), { isStandby: false })] });
  assert.equal(X.evaluateStandby(grInput({ changeOptions: control, packages: standbyNamed })).ok, true, 'the control: the flag is what excluded it');
});

check('5. a target LEVANT recognises only from Starlink\'s words is never written to — the recorded package or not', () => {
  // The same M1696 offer, with the server naming the Unlimited product by its
  // description only (an id it has not seen): recognised, refused for the write.
  const words = levant('unlimited', { ...GR_OFFERED, [GR_UNLIMITED]: described('unlimited') });
  const refused = X.evaluateStandby(grInput({ packages: words }));
  assert.deepEqual(refused.reasons, [R.PROVIDER_PRODUCT_NOT_TRUSTED]);
  assert.equal(refused.target, undefined, 'a target was offered for the write');
  // Not «not offered» and not «unknown package»: LEVANT did recognise it.
  assert.ok(!refused.reasons.includes(R.PACKAGE_NOT_OFFERED) && !refused.reasons.includes(R.STORED_PACKAGE_UNKNOWN));
  // An unknown source, or none (an older server), is no more trusted than words.
  for (const plan of [{ package: 'unlimited', source: 'unknown' }, { package: 'unlimited' }, { package: 'unlimited', source: 'KNOWN_PRODUCT_ID' }]) {
    refusedWith(X.evaluateStandby(grInput({ packages: levant('unlimited', { ...GR_OFFERED, [GR_UNLIMITED]: plan }) })), R.PROVIDER_PRODUCT_NOT_TRUSTED);
  }
  // Residential that a server (wrongly) read as Unlimited from words: still never a write target.
  const residential = grOptions({ changeOptions: [option('gr-consumer-subscription-residential-100-mbps-0526', nowOnly(35, 30, 9))] });
  refusedWith(X.evaluateStandby(grInput({ changeOptions: residential, packages: levant('unlimited', { 'gr-consumer-subscription-residential-100-mbps-0526': described('unlimited') }) })), R.PROVIDER_PRODUCT_NOT_TRUSTED);
  // The page cannot vouch for a product: Starlink's own fields decide nothing here.
  const vouched = grOptions({ changeOptions: [option(GR_UNLIMITED, nowOnly(95, 84.54, 25.36), { source: 'known_product_id', trusted: true })] });
  refusedWith(X.evaluateStandby(grInput({ changeOptions: vouched, packages: words })), R.PROVIDER_PRODUCT_NOT_TRUSTED);
  // The preflight on the fresh read refuses the same way: nothing is sent.
  const confirmed = X.evaluateStandby(grInput()).target;
  stateChangedWith(X.preflight({ path: 'standby', accountReferenceId: 'ACC-DF-1111000-46', subscriptionReferenceId: REF, productId: GR_UNLIMITED, confirmed }, grInput({ packages: words }), NOW), R.PROVIDER_PRODUCT_NOT_TRUSTED);
  // The control: the observed id, known to the server, is the target.
  assert.equal(X.evaluateStandby(grInput()).target.productId, GR_UNLIMITED);
  assert.equal(X.isTrustedForProviderWrite(known('unlimited')), true);
  assert.equal(X.isTrustedForProviderWrite(described('unlimited')), false);
});

check('a target offered only for the next billing date is refused, never scheduled', () => {
  const later = grOptions({ changeOptions: [option(GR_UNLIMITED, [twoVariants(95, 84.54, 25.36)[0]])] });
  refusedWith(X.evaluateStandby(grInput({ changeOptions: later })), R.NO_IMMEDIATE_VARIANT);
});

check('Standby is two structured fields: the line\'s flag and its own current product', () => {
  // The current product is another product: not this line's Standby.
  refusedWith(X.evaluateStandby(grInput({ changeOptions: grOptions({ currentProduct: { productId: GR_UNLIMITED, isStandby: false } }) })), R.CURRENT_PRODUCT_MISMATCH);
  // The line says Standby, its product does not: refused.
  refusedWith(X.evaluateStandby(grInput({ changeOptions: grOptions({ currentProduct: { productId: GR_STANDBY, isStandby: false } }) })), R.NOT_STANDBY);
  // On the way in: wait.
  refusedWith(X.evaluateStandby(grInput({ serviceLine: serviceLine(grSub({ isStandbyPending: true })) })), R.STANDBY_PENDING);
});

check('a billing suspension refuses both paths first, with its own reason', () => {
  const standby = X.evaluateStandby(grInput({ billingSuspended: true }));
  assert.equal(standby.ok, false);
  assert.equal(standby.reasons[0], R.BILLING_SUSPENDED);
  const ended = X.evaluate(input({ billingSuspended: true }));
  assert.equal(ended.ok, false);
  assert.equal(ended.reasons[0], R.BILLING_SUSPENDED);
  // A line not offered its plan AND held for a bill: the bill, never "use Standby".
  const notOffered = X.evaluate(input({ billingSuspended: true, changeOptions: changeOptions({ changeOptions: [option(ROAM_100)] }) }));
  assert.ok(notOffered.reasons.includes(R.NOT_OFFERED), 'the fixture lost its offer problem');
  assert.equal(notOffered.standbyWouldHelp, false);
  assert.equal(X.evaluate(input({ changeOptions: changeOptions({ changeOptions: [option(ROAM_100)] }) })).standbyWouldHelp, true, 'the control');
  // The controls: not suspended, or not known (a failed read), decides nothing.
  assert.equal(X.evaluate(input({ billingSuspended: false })).ok, true);
  assert.equal(X.evaluate(input({ billingSuspended: null })).ok, true);
  assert.equal(X.evaluateStandby(grInput({ billingSuspended: null })).ok, true);
});

check('preflight asks LEVANT\'s package again: a package that moved is not the reactivation confirmed', () => {
  const confirmed = X.evaluateStandby(grInput()).target;
  const pending = { path: 'standby', accountReferenceId: 'ACC-DF-1111000-46', subscriptionReferenceId: REF, productId: GR_UNLIMITED, confirmed };
  stateChangedWith(X.preflight(pending, grInput({ packages: levant('100gb', GR_OFFERED) }), NOW), R.TARGET_WITHDRAWN);
  stateChangedWith(X.preflight(pending, grInput({ packages: null }), NOW), R.LEVANT_PLAN_UNAVAILABLE);
  assert.equal(X.preflight(pending, grInput(), NOW).ok, true, 'the control');
});

check('the gr- read-back: out of Standby on the target, or not verified', () => {
  const back = (o = {}) => serviceLine(grSub({ productId: GR_UNLIMITED, isStandby: false, active: true, endDate: null, ...o }));
  assert.deepEqual(X.verify(back(), REF, GR_UNLIMITED, { fromStandby: true }), { verified: true, reason: null });
  assert.equal(X.verify(back({ isStandbyPending: true }), REF, GR_UNLIMITED, { fromStandby: true }).reason, 'still_standby');
  assert.equal(X.verify(serviceLine(grSub()), REF, GR_UNLIMITED, { fromStandby: true }).reason, 'still_standby');
  assert.equal(X.verify(back({ productId: GR_100 }), REF, GR_UNLIMITED, { fromStandby: true }).reason, 'product_changed');
});

check('the ended-line path still refuses Standby', () => {
  refusedWith(X.evaluate(standbyInput()), R.STANDBY);
});

// ---- 9. exact cents ---------------------------------------------------------------------

check('a due-now total ONE cent away from its lines is refused — no tolerance', () => {
  // This passed until the final review: the check was "more than one cent".
  const endedOff = changeOptions({ changeOptions: [option(UNLIMITED, [variant({
    immediateCharges: [{ amount: 12.5, isoCurrencyCode: 'EUR', transactionType: 0 }],
    oneTimeAmount: 12.49,
  })])] });
  refusedWith(X.evaluate(input({ changeOptions: endedOff })), R.PRICING_UNREADABLE);

  const standbyOff = twoVariants(95, 84.54, 25.36);
  standbyOff[1].oneTimeAmount = 59.19;
  refusedWith(X.evaluateStandby(standbyInput({ changeOptions: standbyOptions({ changeOptions: [option(UNLIMITED, standbyOff)] }) })), R.PRICING_UNREADABLE);

  // The controls: the exact totals are accepted.
  const exact = twoVariants(95, 84.54, 25.36);
  assert.equal(exact[1].oneTimeAmount, 59.18);
  assert.equal(X.evaluateStandby(standbyInput({ changeOptions: standbyOptions({ changeOptions: [option(UNLIMITED, exact)] }) })).ok, true);
});

// ---- 10. preflight: the gate on the read taken after Confirm ------------------------------

const standbyChoice = (state = standbyInput()) => X.evaluateStandby(state).targets.find((t) => t.productId === UNLIMITED);
const standbyPending = (confirmed = standbyChoice()) => ({
  path: 'standby', accountReferenceId: 'ACC-DF-1111000-46', subscriptionReferenceId: REF, productId: UNLIMITED, confirmed,
});
const endedPending = () => ({
  path: 'ended_line', accountReferenceId: 'ACC-DF-1111000-46', subscriptionReferenceId: REF, productId: UNLIMITED,
  confirmed: X.evaluate(input()).plan,
});
const stateChanged = (result, reason) => {
  assert.equal(result.ok, false);
  assert.equal(result.kind, 'state_changed');
  assert.ok(result.reasons.includes(reason), `expected ${reason}, got ${JSON.stringify(result.reasons)}`);
};

check('preflight: an unchanged line at unchanged figures passes, with the proven request', () => {
  const standby = X.preflight(standbyPending(), standbyInput(), NOW);
  assert.equal(standby.ok, true, JSON.stringify(standby));
  assert.deepEqual(standby.request, X.buildUpdateRequest(REF, UNLIMITED));
  const ended = X.preflight(endedPending(), input(), NOW);
  assert.equal(ended.ok, true, JSON.stringify(ended));
  assert.deepEqual(ended.request, X.buildUpdateRequest(REF, UNLIMITED));
});

check('preflight: an ended line that is active again stops', () => {
  stateChanged(X.preflight(endedPending(), input({ serviceLine: serviceLine(subscription({ active: true, endDate: null })) }), NOW), R.ALREADY_ACTIVE);
});

check('preflight: an ended line that became resumable, or suspended, stops', () => {
  stateChanged(X.preflight(endedPending(), input({ serviceLine: serviceLine(subscription({ canResumeService: true })) }), NOW), R.RESUME_PATH);
  stateChanged(X.preflight(endedPending(), input({ serviceLine: serviceLine(subscription({ isSuspended: true })) }), NOW), R.SUSPENDED);
});

check('preflight: an ended line that entered Standby is not quietly re-routed', () => {
  stateChanged(X.preflight(endedPending(), standbyInput(), NOW), R.PATH_CHANGED);
});

check('preflight: a line that left Standby stops', () => {
  const left = serviceLine(standbySub({ productId: UNLIMITED, isStandby: false }));
  stateChanged(X.preflight(standbyPending(), standbyInput({ serviceLine: left }), NOW), R.PATH_CHANGED);
});

check('preflight: Standby still pending, or paused, stops', () => {
  stateChanged(X.preflight(standbyPending(), standbyInput({ serviceLine: serviceLine(standbySub({ isStandbyPending: true })) }), NOW), R.STANDBY_PENDING);
  stateChanged(X.preflight(standbyPending(), standbyInput({ serviceLine: serviceLine(standbySub({ isPaused: true })) }), NOW), R.PAUSED);
});

check('preflight: LEVANT\'s package no longer offered stops — the other package is never taken instead', () => {
  const withoutUnlimited = standbyOptions({ changeOptions: [option(ROAM_100, twoVariants(45, 37.11, 11.13))] });
  stateChanged(X.preflight(standbyPending(), standbyInput({ changeOptions: withoutUnlimited }), NOW), R.PACKAGE_NOT_OFFERED);
});

check('preflight: the chosen plan left out for its own reason stops with that reason', () => {
  const scheduledOnly = standbyOptions({ changeOptions: [
    option(ROAM_100, twoVariants(45, 37.11, 11.13)),
    option(UNLIMITED, [twoVariants(95, 84.54, 25.36)[0]]),
  ] });
  stateChanged(X.preflight(standbyPending(), standbyInput({ changeOptions: scheduledOnly }), NOW), R.NO_IMMEDIATE_VARIANT);
});

check('preflight: a changed subscription reference stops', () => {
  const moved = serviceLine(standbySub({ subscriptionReferenceId: 'bbbbbbbb-5c2e-4f7a-9d1b-2a6c0e9f4b11' }));
  stateChanged(X.preflight(standbyPending(), standbyInput({ serviceLine: moved }), NOW), R.REFERENCE_CHANGED);
});

check('preflight: a changed ACC stops', () => {
  const line = serviceLine(standbySub());
  line.content.accountReferenceId = 'ACC-DF-2222000-11';
  stateChanged(X.preflight(standbyPending(), standbyInput({ serviceLine: line }), NOW), R.ACCOUNT_CHANGED);
});

check('preflight: an ended line whose product changed stops', () => {
  const other = input({
    serviceLine: serviceLine(subscription({ productId: ROAM_100 })),
    changeOptions: changeOptions({ currentProduct: { ...changeOptions().content.currentProduct, productId: ROAM_100 } }),
  });
  stateChanged(X.preflight(endedPending(), other, NOW), R.PRODUCT_CHANGED);
});

check('preflight: 59.18 confirmed, 58.54 now — a price change naming the due-now figures', () => {
  const later = standbyOptions({ changeOptions: [option(UNLIMITED, twoVariants(95, 83.90, 25.36))] });
  const result = X.preflight(standbyPending(), standbyInput({ changeOptions: later }), NOW);
  assert.equal(result.ok, false);
  assert.equal(result.kind, 'price_changed');
  assert.equal(result.choice.dueNow.amount, 58.54);
  assert.deepEqual(result.changed, ['due_now_amount', 'charges']);
});

check('preflight: a surcharge that appeared is a price change, and so is the payment it now needs', () => {
  const result = X.preflight(endedPending(), input({ demandSurcharge: demandSurcharge(5) }), NOW);
  assert.equal(result.kind, 'price_changed');
  assert.deepEqual(result.changed, ['surcharge_amount', 'payment_required']);
});

check('preflight: a moved billing date, a moved credit, or a new monthly amount is a price change', () => {
  const date = twoVariants(95, 84.54, 25.36);
  date[1].recurringCharges[0].effectiveTimestamp = '2026-10-27T00:00:00+00:00';
  assert.deepEqual(X.preflight(standbyPending(), standbyInput({ changeOptions: standbyOptions({ changeOptions: [option(UNLIMITED, date)] }) }), NOW).changed,
    ['recurring_effective_date']);

  // Same net, different components: the dialog would have read differently.
  const components = standbyOptions({ changeOptions: [option(UNLIMITED, twoVariants(95, 85.54, 26.36))] });
  assert.deepEqual(X.preflight(standbyPending(), standbyInput({ changeOptions: components }), NOW).changed, ['charges', 'credits']);

  const monthly = standbyOptions({ changeOptions: [option(UNLIMITED, twoVariants(99, 84.54, 25.36))] });
  assert.deepEqual(X.preflight(standbyPending(), standbyInput({ changeOptions: monthly }), NOW).changed, ['recurring_amount']);
});

check('changedFacts compares every figure the dialog shows, and nothing else', () => {
  assert.deepEqual(Object.keys(X.confirmationFacts(standbyChoice())), [
    'product', 'recurring_amount', 'recurring_currency', 'recurring_effective_date', 'due_now_amount', 'due_now_currency',
    'charges', 'credits', 'surcharge_amount', 'surcharge_currency', 'payment_required',
  ]);
  assert.deepEqual(X.changedFacts(standbyChoice(), standbyChoice()), []);
  // A plan's display name is not a figure.
  assert.deepEqual(X.changedFacts(standbyChoice(), { ...standbyChoice(), planName: 'x' }), []);
});

// ---- 11. consumeFromPool alone is not a data pool (0.8.1) ----------------------------
//
// SL-DF-9862480-53118-63, read live on 2026-09-28 with GETs only: ended on
// 26 September, its own Unlimited offered back as ONE immediate variant with
// `dataBlocks: []` and no pool ID anywhere, nothing due now — and
// `consumeFromPool: true` with `dataPoolId` and `delayedDataPoolId` both null.
// 0.8.0 refused it as data_pool on that flag alone. The proven Standby line
// carried the same flag with no pool and `{}` succeeded.

const LIVE_REF = '6b2e4f7a-7bd3-417c-a294-c425d1c9860d';
const liveLine = (overrides = {}) => serviceLine(subscription({
  subscriptionReferenceId: LIVE_REF,
  endDate: '2026-09-26T00:00:00+00:00',
  consumeFromPool: true, dataPoolId: null, delayedDataPoolId: null, delayedProductId: null,
  ...overrides,
}));
const liveOptions = (variantOverrides = {}, responseOverrides = {}) => changeOptions({
  changeOptions: [option(UNLIMITED, [variant({ dataBlocks: [], ...variantOverrides })], responseOverrides)],
});
const live = (lineOverrides = {}, variantOverrides = {}, responseOverrides = {}) =>
  input({ serviceLine: liveLine(lineOverrides), changeOptions: liveOptions(variantOverrides, responseOverrides) });

check('the live line: consumeFromPool with no pool ID is accepted, on its own product, with the proven request', () => {
  const result = X.evaluate(live());
  assert.equal(result.ok, true, JSON.stringify(result.reasons));
  assert.equal(result.plan.path, 'ended_line');
  assert.equal(result.plan.productId, UNLIMITED);
  assert.deepEqual(result.plan.dueNow, { amount: 0, currency: 'EUR', charges: [], credits: [] });
  assert.deepEqual(X.buildUpdateRequest(result.plan.subscriptionReferenceId, result.plan.productId), {
    path: `/api/webagg/v1/public/subscriptions/line/${LIVE_REF}/product/${UNLIMITED}/update?schedule=false`,
    body: '{}',
  });
});

check('F: the same shape without the flag is still accepted', () => {
  assert.equal(X.evaluate(live({ consumeFromPool: false })).ok, true);
});

check('A: the flag with a real pool ID is refused', () => {
  refusedWith(X.evaluate(live({ dataPoolId: 'pool-1' })), R.DATA_POOL);
});

check('B: the flag with a pool delayed onto the line is refused', () => {
  refusedWith(X.evaluate(live({ delayedDataPoolId: 'pool-2' })), R.DATA_POOL);
});

check('C: no pool on the line, but the offered variant names one — refused', () => {
  refusedWith(X.evaluate(live({}, { dataPoolId: 'pool-3' })), R.UNSUPPORTED_OPTION);
});

check('D: no pool on the line, but the offered variant needs data blocks — refused', () => {
  refusedWith(X.evaluate(live({}, { dataBlocks: [{ productId: 'db-1', count: 1 }] })), R.UNSUPPORTED_OPTION);
});

check('E: no pool on the line, but the offered product names one — refused', () => {
  refusedWith(X.evaluate(live({}, {}, { dataPoolId: 'pool-4' })), R.UNSUPPORTED_OPTION);
});

check('every refusal an employee can meet has an Arabic sentence', () => {
  const missing = Object.values(R).filter((reason) => typeof globalThis.EXT_STRINGS['ops_reactivate_refused_' + reason] !== 'string');
  assert.deepEqual(missing, []);
});

if (failures.length > 0) {
  console.error(`\n${failures.length} reactivation case(s) failed`);
  process.exit(1);
}

console.log(`\n${passed} cases passed`);
