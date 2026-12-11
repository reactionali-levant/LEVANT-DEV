/*
 * What the page observer's facts become, executed rather than read.
 *
 * Two things are pinned: a product update is a reactivation only when the
 * state BEFORE it proves one — never from the URL — and a message that does
 * not hold together is dropped rather than recorded, because another script on
 * Starlink's page could post the same shape.
 *
 * Called by `UnifiedExtensionPackageTest`, which fails if this exits non-zero.
 *
 * argv: <path to the extension directory>
 */

import { strict as assert } from 'node:assert';
import { pathToFileURL } from 'node:url';
import path from 'node:path';

const dir = process.argv[2];
await import(pathToFileURL(path.join(dir, 'ops/operation-events.js')).href);

const E = globalThis.OPS_OPERATION_EVENTS;
assert.ok(E, 'operation-events.js did not publish OPS_OPERATION_EVENTS');
const OP = E.OPERATIONS;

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

const SL = 'SL-DF-9862000-72';
const REF = 'afd84301-5c2e-4f7a-9d1b-2a6c0e9f4b11';
const UNLIMITED = 'cy-consumer-subscription-mini-mobile-regional-increased-0526';
const ROAM_100 = 'cy-consumer-subscription-roam-100-0526';

const update = (overrides = {}) => ({
  source: 'slrc-observer',
  v: 1,
  kind: 'product_update',
  reference: REF,
  productId: UNLIMITED,
  schedule: 'false',
  before: { serviceLineId: SL, active: false, isStandby: false, productId: UNLIMITED },
  httpStatus: 200,
  accepted: true,
  errorCodes: [],
  ...overrides,
});

const pause = (overrides = {}) => ({
  source: 'slrc-observer',
  v: 1,
  kind: 'cancel_service',
  serviceLineId: SL,
  isImmediate: false,
  httpStatus: 200,
  accepted: true,
  errorCodes: [],
  ...overrides,
});

// ---- 1. classification -------------------------------------------------------------

const cls = (schedule, productId, before, targetIsStandby = false) => E.classifyObservedUpdate({ schedule, productId, before, targetIsStandby });
const inactive = { active: false, isStandby: false, productId: UNLIMITED };
const standby = { active: true, isStandby: true, productId: 'cy-standby-mode' };
const running = { active: true, isStandby: false, productId: UNLIMITED };

check('an ended line, schedule=false, the same product: reactivation (ended line)', () => {
  assert.deepEqual(cls('false', UNLIMITED, inactive), { operation: OP.SERVICE_REACTIVATE, path: 'ended_line' });
});

check('a Standby line, schedule=false, onto a normal plan: reactivation (from Standby) though the product differs', () => {
  assert.deepEqual(cls('false', UNLIMITED, standby), { operation: OP.SERVICE_REACTIVATE, path: 'standby' });
});

check('a Standby line updated on a schedule is not labelled a reactivation', () => {
  assert.deepEqual(cls('true', UNLIMITED, standby), { operation: OP.SUBSCRIPTION_UPDATE, path: null });
});

check('a running normal line onto another product: plan change', () => {
  assert.deepEqual(cls('false', ROAM_100, running), { operation: OP.SERVICE_PLAN_CHANGE, path: null });
  assert.deepEqual(cls('true', ROAM_100, running), { operation: OP.SERVICE_PLAN_CHANGE, path: null });
});

check('an update INTO Standby is never a plan change — the write was never captured', () => {
  // Proven by Starlink's own flag on the target (0.10.7), whatever the id.
  assert.deepEqual(cls('false', 'cy-standby-mode', running, true), { operation: OP.SUBSCRIPTION_UPDATE, path: null });
  assert.deepEqual(cls('false', 'cy-standby-mode', inactive, true), { operation: OP.SUBSCRIPTION_UPDATE, path: null });
});

// ---- 1b. 0.10.7: the target's Standby-ness is Starlink's flag, never an id ------------

const GR_100 = 'gr-consumer-subscription-roam-100-0526';
const GR_UNLIMITED = 'gr-consumer-subscription-mini-mobile-regional-increased-0526';
const grRunning = { active: true, isStandby: false, productId: GR_UNLIMITED };

check('13. an active cy- plan moved onto cy- Standby is NOT a plan change', () => {
  assert.deepEqual(cls('false', 'cy-standby-mode', running, true), { operation: OP.SUBSCRIPTION_UPDATE, path: null });
});

check('14. an active gr- plan moved onto gr- Standby is NOT a plan change — the id never decided it', () => {
  assert.deepEqual(cls('false', 'gr-standby-mode', grRunning, true), { operation: OP.SUBSCRIPTION_UPDATE, path: null });
  // Whatever the id says: a product Starlink flags Standby is Standby.
  assert.deepEqual(cls('false', 'xx-anything-0726', grRunning, true), { operation: OP.SUBSCRIPTION_UPDATE, path: null });
});

check('15. an active plan onto a different product PROVEN normal is a plan change — in either catalogue', () => {
  assert.deepEqual(cls('false', ROAM_100, running, false), { operation: OP.SERVICE_PLAN_CHANGE, path: null });
  assert.deepEqual(cls('false', GR_100, grRunning, false), { operation: OP.SERVICE_PLAN_CHANGE, path: null });
});

check('16. a different target whose Standby-ness is unknown is a generic update, never a plan change', () => {
  assert.deepEqual(cls('false', ROAM_100, running, null), { operation: OP.SUBSCRIPTION_UPDATE, path: null });
  assert.deepEqual(cls('false', 'gr-standby-mode', grRunning, null), { operation: OP.SUBSCRIPTION_UPDATE, path: null });
});

check('17. Standby onto a product proven normal is the Standby reactivation; unknown or Standby is not', () => {
  const grStandby = { active: true, isStandby: true, productId: 'gr-standby-mode' };
  assert.deepEqual(cls('false', GR_UNLIMITED, grStandby, false), { operation: OP.SERVICE_REACTIVATE, path: 'standby' });
  assert.deepEqual(cls('false', GR_UNLIMITED, grStandby, null), { operation: OP.SUBSCRIPTION_UPDATE, path: null });
  assert.deepEqual(cls('false', 'gr-standby-mode', grStandby, true), { operation: OP.SUBSCRIPTION_UPDATE, path: null });
});

check('an ended line\'s update onto a product Starlink flags Standby is never a reactivation', () => {
  // A page claiming the line's own product is Standby: unclassified, not an ended-line reactivation.
  assert.deepEqual(cls('false', UNLIMITED, inactive, true), { operation: OP.SUBSCRIPTION_UPDATE, path: null });
  assert.deepEqual(cls('false', UNLIMITED, inactive, null), { operation: OP.SERVICE_REACTIVATE, path: 'ended_line' }, 'the control: unknown is the line\'s own product');
});

check('18. a refused update keeps its class and reads as a failure', () => {
  const change = E.fromObserved(update({ productId: GR_100, targetIsStandby: false, before: { serviceLineId: SL, ...grRunning }, accepted: false, httpStatus: 400, errorCodes: ['PLAN_NOT_ALLOWED'] }));
  assert.equal(change.operation, OP.SERVICE_PLAN_CHANGE);
  assert.equal(change.result, 'failure');
  assert.equal(change.succeeded, false);
  const intoStandby = E.fromObserved(update({ productId: 'gr-standby-mode', targetIsStandby: true, before: { serviceLineId: SL, ...grRunning }, accepted: false, httpStatus: 400 }));
  assert.equal(intoStandby.operation, OP.SUBSCRIPTION_UPDATE);
  assert.equal(intoStandby.result, 'failure');
});

check('21. a page message cannot claim targetIsStandby with anything but a boolean', () => {
  const before = { serviceLineId: SL, ...grRunning };
  for (const claim of ['false', 0, 'no', {}, [], undefined, null]) {
    const event = E.fromObserved(update({ productId: GR_100, targetIsStandby: claim, before }));
    assert.equal(event.operation, OP.SUBSCRIPTION_UPDATE, `${JSON.stringify(claim)} was read as "not Standby"`);
  }
  for (const claim of ['true', 1]) {
    const event = E.fromObserved(update({ productId: 'gr-standby-mode', targetIsStandby: claim, before: { serviceLineId: SL, active: true, isStandby: true, productId: 'gr-standby-mode' } }));
    assert.equal(event.operation, OP.SUBSCRIPTION_UPDATE, `${JSON.stringify(claim)} was read as a boolean`);
  }
  // The controls: the strict booleans.
  assert.equal(E.fromObserved(update({ productId: GR_100, targetIsStandby: false, before })).operation, OP.SERVICE_PLAN_CHANGE);
  assert.equal(E.fromObserved(update({ productId: 'gr-standby-mode', targetIsStandby: true, before })).operation, OP.SUBSCRIPTION_UPDATE);
  // Another event version is not ours at all.
  assert.equal(E.fromObserved(update({ v: 2, productId: GR_100, targetIsStandby: false, before })), null);
});

check('an ended line onto ANOTHER product is not a reactivation', () => {
  assert.deepEqual(cls('false', ROAM_100, inactive), { operation: OP.SUBSCRIPTION_UPDATE, path: null });
});

check('without an observed before-state it is never labelled anything', () => {
  assert.deepEqual(cls('false', UNLIMITED, null), { operation: OP.SUBSCRIPTION_UPDATE, path: null });
  assert.deepEqual(cls('false', UNLIMITED, { active: null, isStandby: false, productId: UNLIMITED }), { operation: OP.SUBSCRIPTION_UPDATE, path: null });
});

check('a running line whose Standby flag was not read is not called a plan change', () => {
  assert.deepEqual(cls('false', ROAM_100, { active: true, isStandby: null, productId: UNLIMITED }), { operation: OP.SUBSCRIPTION_UPDATE, path: null });
});

check('scheduled, or on an active line, the same product is an unclassified update', () => {
  assert.deepEqual(cls('true', UNLIMITED, inactive), { operation: OP.SUBSCRIPTION_UPDATE, path: null });
  assert.deepEqual(cls(null, UNLIMITED, inactive), { operation: OP.SUBSCRIPTION_UPDATE, path: null });
  assert.deepEqual(cls('false', UNLIMITED, running), { operation: OP.SUBSCRIPTION_UPDATE, path: null });
});

// ---- 2. the event each message becomes ----------------------------------------------

check('a pause on Starlink\'s page is a starlink_ui service_pause', () => {
  assert.deepEqual(E.fromObserved(pause()), {
    operation: OP.SERVICE_PAUSE,
    source: 'starlink_ui',
    result: 'success',
    serviceLineId: SL,
    productId: null,
    errorCode: null,
    details: { http_status: 200, is_immediate: false },
    succeeded: true,
  });
});

check('a refused pause is a failure, with the provider\'s codes', () => {
  const event = E.fromObserved(pause({ httpStatus: 403, accepted: false, errorCodes: ['MFA_PROTECTED_ENDPOINT'] }));
  assert.equal(event.result, 'failure');
  assert.equal(event.errorCode, 'provider_refused');
  assert.equal(event.succeeded, false);
  assert.deepEqual(event.details, { http_status: 403, provider_error_codes: ['MFA_PROTECTED_ENDPOINT'], is_immediate: false });
});

check('a matching reactivation carries the line, the product and its path', () => {
  const event = E.fromObserved(update());
  assert.equal(event.operation, OP.SERVICE_REACTIVATE);
  assert.equal(event.serviceLineId, SL);
  assert.equal(event.productId, UNLIMITED);
  assert.deepEqual(event.details, { http_status: 200, schedule: false, reactivation_path: 'ended_line' });
});

check('a reactivation from Standby carries the standby path and the chosen product', () => {
  const event = E.fromObserved(update({ targetIsStandby: false, before: { serviceLineId: SL, active: true, isStandby: true, productId: 'cy-standby-mode' } }));
  assert.equal(event.operation, OP.SERVICE_REACTIVATE);
  assert.equal(event.details.reactivation_path, 'standby');
  assert.equal(event.productId, UNLIMITED);
});

check('a scheduled pause carries the stop date Starlink answered', () => {
  const event = E.fromObserved(pause({ effectiveAt: '2026-10-26T00:00:00+00:00' }));
  assert.deepEqual(event.details, { http_status: 200, is_immediate: false, effective_at: '2026-10-26T00:00:00+00:00' });
});

check('a stop date that is not a timestamp, or on a refused pause, is dropped', () => {
  assert.equal(E.fromObserved(pause({ effectiveAt: 'soon' })).details.effective_at, undefined);
  assert.equal(E.fromObserved(pause({ effectiveAt: '2026-10-26T00:00:00Z', accepted: false, httpStatus: 400 })).details.effective_at, undefined);
});

check('Starlink\'s own Resume is a cancelled scheduled stop — never a reactivation', () => {
  const event = E.fromObserved({ source: 'slrc-observer', v: 1, kind: 'subscription_resume', reference: REF,
    before: { serviceLineId: SL }, httpStatus: 200, accepted: true, errorCodes: [] });
  assert.deepEqual(event, {
    operation: OP.SERVICE_PAUSE_CANCELLED, source: 'starlink_ui', result: 'success', serviceLineId: SL,
    productId: null, errorCode: null, details: { http_status: 200 }, succeeded: true,
  });
  assert.notEqual(event.operation, OP.SERVICE_REACTIVATE);
});

check('a refused Resume is a failed cancellation', () => {
  const event = E.fromObserved({ source: 'slrc-observer', v: 1, kind: 'subscription_resume', reference: REF,
    before: null, httpStatus: 400, accepted: false, errorCodes: ['NOTHING_TO_RESUME'] });
  assert.equal(event.result, 'failure');
  assert.equal(event.serviceLineId, null);
});

check('an update with no before-state is recorded as unclassified, with no line', () => {
  const event = E.fromObserved(update({ before: null }));
  assert.equal(event.operation, OP.SUBSCRIPTION_UPDATE);
  assert.equal(event.serviceLineId, null);
});

// ---- 3. what does not hold together is dropped ---------------------------------------

const DROPPED = [
  ['another source', update({ source: 'somebody-else' })],
  ['another version', update({ v: 2 })],
  ['an unknown kind', update({ kind: 'delete_account' })],
  ['no status', update({ httpStatus: undefined })],
  ['a status that is not one', update({ httpStatus: 999 })],
  ['accepted that is not a boolean', update({ accepted: 'yes' })],
  ['a reference that is a path', update({ reference: '../../x' })],
  ['a product that is not an id', update({ productId: 'Roam Unlimited' })],
  ['a pause with no line', pause({ serviceLineId: undefined })],
  ['a pause on a line that is not one', pause({ serviceLineId: 'javascript:alert(1)' })],
  ['a resume on a reference that is a path', { source: 'slrc-observer', v: 1, kind: 'subscription_resume', reference: '../x', httpStatus: 200, accepted: true }],
  ['nothing', null],
  ['a string', 'service_pause'],
];

for (const [name, message] of DROPPED) {
  check(`dropped: ${name}`, () => {
    assert.equal(E.fromObserved(message), null);
  });
}

check('a before-state with a malformed line keeps the classification but names no line', () => {
  const event = E.fromObserved(update({ before: { serviceLineId: '<b>', active: false, isStandby: false, productId: UNLIMITED } }));
  assert.equal(event.operation, OP.SERVICE_REACTIVATE);
  assert.equal(event.serviceLineId, null);
});

check('provider codes keep only short codes', () => {
  const event = E.fromObserved(pause({ accepted: false, httpStatus: 400, errorCodes: ['OK_CODE', 'has spaces', 42, 'X'.repeat(90)] }));
  assert.deepEqual(event.details.provider_error_codes, ['OK_CODE']);
});

// ---- 3d. 0.21.0: a Priority line's data blocks, on Starlink's own editor --------------

const B50 = 'cy-consumer-local-priority-50gb-data-block';
const B500 = 'cy-consumer-local-priority-500gb-data-block';
const POOL = 'DP-7f3a9c11-0b2e';
const TARGET = [{ productId: B50, count: 2 }, { productId: B500, count: 0 }];
const recurring = (extra = {}) => ({
  source: 'slrc-observer', v: 1, kind: 'recurring_data', reference: REF, before: { serviceLineId: SL },
  applyToCurrentMonth: true, blocks: TARGET, httpStatus: 200, accepted: true, errorCodes: [], ...extra,
});
const bulk = (extra = {}) => ({
  source: 'slrc-observer', v: 1, kind: 'bulk_reserved', dataPoolId: POOL, serviceLineId: SL,
  applyToCurrentMonth: false, blocks: TARGET, httpStatus: 200, accepted: true, errorCodes: [], ...extra,
});

check('«add to current cycle» accepted is a data-block change, success, with its path, flag and target', () => {
  const event = E.fromObserved(recurring());
  assert.deepEqual(
    [event.operation, event.source, event.result, event.serviceLineId, event.productId, event.errorCode, event.succeeded],
    [OP.DATA_BLOCK_CHANGE, 'starlink_ui', 'success', SL, null, null, true],
  );
  assert.deepEqual(event.details, {
    http_status: 200, change_path: 'recurring_data', apply_to_current_month: true,
    data_blocks: [{ product_id: B50, count: 2 }, { product_id: B500, count: 0 }],
  });
  // What the sync's read must show.
  assert.deepEqual(event.change, { subscriptionReferenceId: REF, dataPoolId: null, blocks: TARGET, currentCycle: true });
});

check('a refused one is a failure, and nothing follows it', () => {
  const event = E.fromObserved(recurring({ accepted: false, httpStatus: 400, errorCodes: ['DataBlocks.Invalid'] }));
  assert.deepEqual([event.result, event.errorCode, event.succeeded], ['failure', 'provider_refused', false]);
  assert.deepEqual(event.details.provider_error_codes, ['DataBlocks.Invalid']);
});

check('the monthly path is never a proven success: verification_unknown, the read decides', () => {
  const event = E.fromObserved(bulk());
  assert.deepEqual([event.operation, event.result, event.serviceLineId, event.succeeded], [OP.DATA_BLOCK_CHANGE, 'verification_unknown', SL, true]);
  assert.deepEqual([event.details.change_path, event.details.apply_to_current_month], ['bulk_reserved', false]);
  assert.deepEqual(event.change, { subscriptionReferenceId: null, dataPoolId: POOL, blocks: TARGET, currentCycle: false });
  assert.equal(E.fromObserved(bulk({ accepted: false, httpStatus: 500 })).result, 'failure');
});

check('a target that does not hold together is dropped whole, and the event still names the path', () => {
  for (const blocks of [
    [{ productId: B50, count: 2 }, { productId: 'BAD ID', count: 1 }],
    [{ productId: B50, count: 41 }],
    [{ productId: B50, count: -1 }],
    [{ productId: B50, count: 1.5 }],
    [],
    'x',
    Array.from({ length: 9 }, () => ({ productId: B50, count: 1 })),
  ]) {
    const event = E.fromObserved(recurring({ blocks }));
    assert.equal(event.details.data_blocks, undefined, JSON.stringify(blocks));
    assert.equal(event.change.blocks, null);
    assert.equal(event.details.change_path, 'recurring_data');
  }
  // A flag that is not a boolean claims nothing.
  const event = E.fromObserved(recurring({ applyToCurrentMonth: 'true' }));
  assert.equal(event.details.apply_to_current_month, undefined);
  assert.equal(event.change.currentCycle, null);
});

check('a malformed reference, pool or line is not an event — or names no line', () => {
  assert.equal(E.fromObserved(recurring({ reference: 'x' })), null);
  assert.equal(E.fromObserved(bulk({ dataPoolId: '../../x' })), null);
  assert.equal(E.fromObserved(bulk({ serviceLineId: 'not-a-line' })).serviceLineId, null);
  assert.equal(E.fromObserved(recurring({ before: null })).serviceLineId, null);
  assert.equal(E.fromObserved(recurring({ before: { serviceLineId: 'evil' } })).serviceLineId, null);
});

// ---- 4. display values ----------------------------------------------------------------

check('a display value loses markup and control characters and is bounded', () => {
  assert.equal(E.displayValue('<script>x</script>'), 'script x /script');
  assert.equal(E.displayValue('a\u0000b\nc'), 'a b c');
  assert.equal(E.displayValue('  '), null);
  assert.equal(E.displayValue(null), null);
  assert.equal(E.displayValue('x'.repeat(200)).length, 120);
  assert.equal(E.displayValue('فعال'), 'فعال');
});

check('replacement success needs both accepted writes and same-attempt verified readback', () => {
  assert.equal(OP.BILLING_CONTACT_REPLACE, 'billing_contact_replace');
  const proof={createAccepted:true,deleteAccepted:true,readbackVerified:true,recovered:false};
  assert.equal(E.replacementResult(proof),'success');
  for(const key of ['createAccepted','deleteAccepted','readbackVerified']) {
    assert.equal(E.replacementResult({...proof,[key]:false}),'verification_unknown');
    assert.equal(E.replacementResult({...proof,[key]:'true'}),'verification_unknown');
  }
  assert.equal(E.replacementResult({...proof,recovered:true}),'verification_unknown');
  assert.equal(E.replacementResult(), 'verification_unknown');
});

if (failures.length > 0) {
  console.error(`\n${failures.length} operation-event case(s) failed`);
  process.exit(1);
}

console.log(`\n${passed} cases passed`);
