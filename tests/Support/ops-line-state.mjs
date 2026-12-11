/*
 * Executes extension/ops/line-state.js — the ONE answer to "what state is
 * this line in", which the workspace badge and every reactivation step share.
 *
 *   node tests/Support/ops-line-state.mjs <extension dir>
 */
import assert from 'node:assert/strict';
import { pathToFileURL } from 'node:url';
import path from 'node:path';

const dir = process.argv[2];
await import(pathToFileURL(path.join(dir, 'ops/line-state.js')).href);
const L = globalThis.OPS_LINE_STATE;
const { STATE } = L;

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

check('every state, from the flags alone', () => {
  assert.equal(L.classify({ active: true, isStandby: false, isStandbyPending: true }), STATE.STANDBY_PENDING);
  assert.equal(L.classify({ active: true, isStandby: true, isStandbyPending: false }), STATE.STANDBY);
  assert.equal(L.classify({ active: false, isSuspended: true, isStandby: false }), STATE.SUSPENDED);
  assert.equal(L.classify({ active: true, isPaused: true, isStandby: false }), STATE.PAUSED);
  assert.equal(L.classify({ active: true, isStandby: false }), STATE.ACTIVE);
  assert.equal(L.classify({ active: false, isStandby: false }), STATE.INACTIVE);
  assert.equal(L.classify({}), STATE.UNKNOWN);
  assert.equal(L.classify(null), STATE.UNKNOWN);
});

check('Standby needs no product id: any catalogue\'s Standby is Standby', () => {
  // M1696 (gr-) and the first capture (cy-): the same flags, the same state.
  for (const productId of ['gr-standby-mode', 'cy-standby-mode', 'xx-anything']) {
    assert.equal(L.fromProvider({ productId, active: true, isStandby: true, isStandbyPending: false }), STATE.STANDBY);
  }
  // And a Standby product id with the flag false is NOT Standby by its name.
  assert.equal(L.fromProvider({ productId: 'cy-standby-mode', active: true, isStandby: false }), STATE.ACTIVE);
});

check('the line\'s own current product speaks only when the flag was not read', () => {
  const options = (productId, isStandby) => ({ content: { currentProduct: { productId, isStandby } } });
  const unread = { productId: 'gr-standby-mode', active: true };
  assert.equal(L.fromProvider(unread, options('gr-standby-mode', true)), STATE.STANDBY);
  // Another product's flag says nothing about this line.
  assert.equal(L.fromProvider(unread, options('gr-other', true)), STATE.ACTIVE);
  // Without change options: the flags alone.
  assert.equal(L.fromProvider(unread), STATE.ACTIVE);
});

check('a contradiction is unknown, never a vote', () => {
  const options = { content: { currentProduct: { productId: 'gr-standby-mode', isStandby: true } } };
  assert.equal(L.fromProvider({ productId: 'gr-standby-mode', active: true, isStandby: false }, options), STATE.UNKNOWN);
  assert.equal(L.classify({ active: true, isStandby: false, productIsStandby: true }), STATE.UNKNOWN);
  // The other way round: the line says Standby, its own product says it is not.
  assert.equal(L.fromProvider({ productId: 'gr-standby-mode', active: true, isStandby: true }, { content: { currentProduct: { productId: 'gr-standby-mode', isStandby: false } } }), STATE.UNKNOWN);
  assert.equal(L.classify({ active: true, isStandby: false, productIsStandby: false }), STATE.ACTIVE, 'the control');
  assert.equal(L.classify({ active: true, isStandby: true, productIsStandby: true }), STATE.STANDBY, 'the control: both say Standby');
});

check('the snapshot\'s snake_case flags are the same answer', () => {
  assert.equal(L.fromSnapshot({ active: true, is_standby: true, is_standby_pending: false }), STATE.STANDBY);
  assert.equal(L.fromSnapshot({ active: true, is_standby: false, is_standby_pending: true }), STATE.STANDBY_PENDING);
  assert.equal(L.fromSnapshot({ active: false, is_suspended: true }), STATE.SUSPENDED);
  assert.equal(L.fromSnapshot({ active: true }), STATE.ACTIVE);
  assert.equal(L.isStandbyState(STATE.STANDBY_PENDING), true);
  assert.equal(L.isStandbyState(STATE.ACTIVE), false);
});

if (failures.length > 0) {
  console.error(`\n${failures.length} line-state case(s) failed`);
  process.exit(1);
}
console.log(`\n${passed} cases passed`);
