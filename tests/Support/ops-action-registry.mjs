/*
 * The action catalog and registry, executed rather than read.
 *
 * Pinned here: one id, one implementation, whichever surface invokes it; an
 * unknown or unregistered id runs nothing; a second invoke while the first is
 * running — the same action, or another account write — runs nothing;
 * availability is asked again AT execution, so an action a surface showed as
 * available a moment ago cannot be forced; a reloaded extension starts
 * nothing; a failure releases the lock; and the catalog offers no automated
 * plan-change action (including old saved shortcuts), and no
 * label without Arabic copy.
 *
 * And (0.10.1) the two kinds of "not now" stay apart: what an action says
 * about the page (`semanticAvailability`) never contains a lock, the locks
 * are `blocked()` alone, and every lock taken and every lock released is
 * broadcast — whichever surface started the action and however it ended —
 * so a screen that drew the account's buttons as busy redraws them the
 * moment the cool-down ends. The owner hit the opposite: after a billing
 * contact from its shortcut, every account button stayed disabled.
 *
 * Called by `UnifiedExtensionPackageTest`, which fails if this exits non-zero.
 *
 * argv: <path to the extension directory>
 */

import { strict as assert } from 'node:assert';
import { pathToFileURL } from 'node:url';
import path from 'node:path';

const dir = process.argv[2];
for (const file of ['strings.js', 'ops/action-catalog.js', 'ops/action-registry.js', 'ops/shortcuts.js']) {
  await import(pathToFileURL(path.join(dir, file)).href);
}

const CATALOG = globalThis.OPS_ACTION_CATALOG;
const REGISTRY = globalThis.OPS_ACTION_REGISTRY;
const S = globalThis.EXT_STRINGS;
assert.ok(CATALOG && REGISTRY && S, 'a module did not publish its global');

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

/** A registry whose timers fire only when the test says so. */
function harness(options = {}) {
  const timers = [];
  const registry = REGISTRY.create({
    catalog: CATALOG,
    contextAlive: options.contextAlive || (() => true),
    setTimer: (fn, ms) => timers.push({ fn, ms }),
    onError: () => {},
  });
  const flush = () => { while (timers.length) timers.shift().fn(); };
  return { registry, timers, flush };
}

const deferred = () => {
  let resolve;
  const promise = new Promise((r) => { resolve = r; });
  return { promise, resolve };
};

// 1
await check('an unknown id runs nothing and says so', async () => {
  const { registry } = harness();
  const outcome = await registry.invoke('ops.changePlan', { source: 'shortcut' });
  assert.deepEqual(outcome, { invoked: false, reason: REGISTRY.REFUSAL.UNKNOWN });
  assert.equal(registry.blocked('ops.changePlan'), REGISTRY.REFUSAL.UNKNOWN);
});

// 2
await check('only catalog ids can be registered, once each, with an implementation', async () => {
  const { registry } = harness();
  assert.throws(() => registry.register('ops.changePlan', { execute: () => {} }), /unknown action/);
  registry.register('ops.syncLevant', { execute: () => {} });
  assert.throws(() => registry.register('ops.syncLevant', { execute: () => {} }), /registered twice/);
  assert.throws(() => registry.register('ops.pause', {}), /no execute/);
  // A catalog id nobody registered on this page is refused by name, and runs nothing.
  const outcome = await registry.invoke('ops.pause', { source: 'menu' });
  assert.equal(outcome.reason, REGISTRY.REFUSAL.NOT_REGISTERED);
});

// 3
await check('menu, shortcut and panel reach the same implementation', async () => {
  const { registry, flush } = harness();
  const sources = [];
  registry.register('ops.copyReport', { execute: (ctx) => { sources.push(ctx.source); }, cooldownMs: 10 });
  for (const source of ['menu', 'shortcut', 'overlay']) {
    const outcome = await registry.invoke('ops.copyReport', { source });
    assert.equal(outcome.invoked, true);
    flush();
  }
  assert.deepEqual(sources, ['menu', 'shortcut', 'overlay']);
});

// 4
await check('a second invoke of a running action runs nothing — same tick or later', async () => {
  const { registry, flush } = harness();
  const gate = deferred();
  let runs = 0;
  registry.register('ops.syncLevant', { execute: async () => { runs++; await gate.promise; } });
  const first = registry.invoke('ops.syncLevant', { source: 'menu' });
  const second = await registry.invoke('ops.syncLevant', { source: 'shortcut' });
  assert.equal(second.invoked, false);
  assert.equal(second.reason, REGISTRY.REFUSAL.BUSY);
  gate.resolve();
  await first;
  // Through the cool-down too: the result is on screen and the action held.
  assert.equal((await registry.invoke('ops.syncLevant', { source: 'overlay' })).reason, REGISTRY.REFUSAL.BUSY);
  flush();
  assert.equal(registry.state('ops.syncLevant').status, 'idle');
  assert.equal((await registry.invoke('ops.syncLevant', { source: 'menu' })).invoked, true);
  assert.equal(runs, 2);
});

// 5
await check('two account writes never run together; a read beside them does', async () => {
  const { registry, flush } = harness();
  const gate = deferred();
  const ran = [];
  registry.register('ops.executeAll', { execute: async () => { ran.push('all'); await gate.promise; } });
  registry.register('ops.pause', { execute: () => { ran.push('pause'); } });
  registry.register('ops.billingContact', { execute: () => { ran.push('billing'); } });
  registry.register('ops.copyReport', { execute: () => { ran.push('report'); } });

  const all = registry.invoke('ops.executeAll', { source: 'menu' });
  assert.equal((await registry.invoke('ops.pause', { source: 'shortcut' })).reason, REGISTRY.REFUSAL.GROUP_BUSY);
  assert.equal((await registry.invoke('ops.billingContact', { source: 'overlay' })).reason, REGISTRY.REFUSAL.GROUP_BUSY);
  assert.equal(registry.blocked('ops.pause'), REGISTRY.REFUSAL.GROUP_BUSY);
  assert.equal((await registry.invoke('ops.copyReport', { source: 'menu' })).invoked, true);
  gate.resolve();
  await all;
  flush();
  assert.equal(registry.blocked('ops.pause'), null);
  assert.equal((await registry.invoke('ops.pause', { source: 'menu' })).invoked, true);
  assert.deepEqual(ran, ['all', 'report', 'pause']);
});

// 6
await check('availability is asked again at execution, and a refusal there runs nothing', async () => {
  const { registry } = harness();
  let allowed = true;
  let runs = 0;
  const phases = [];
  registry.register('ops.reactivate', {
    available: (context) => { phases.push(context.phase || 'display'); return allowed ? true : { ok: false, reason: 'recent_reactivation', message: 'm' }; },
    execute: () => { runs++; },
  });
  assert.equal((await registry.semanticAvailability('ops.reactivate', { phase: 'display' })).ok, true);
  allowed = false; // the line changed between the panel's read and the press
  const outcome = await registry.invoke('ops.reactivate', { source: 'overlay' });
  assert.deepEqual(outcome, { invoked: false, reason: 'recent_reactivation', message: 'm' });
  assert.equal(runs, 0);
  assert.deepEqual(phases, ['display', 'execute']);
  // And the lock it took to ask is given back.
  assert.equal(registry.blocked('ops.reactivate'), null);
});

await check('an availability check that throws is a refusal, never a pass', async () => {
  const { registry } = harness();
  let runs = 0;
  registry.register('ops.pause', { available: () => { throw new Error('boom'); }, execute: () => { runs++; } });
  const outcome = await registry.invoke('ops.pause', { source: 'shortcut' });
  assert.equal(outcome.invoked, false);
  assert.equal(outcome.reason, REGISTRY.REFUSAL.UNAVAILABLE);
  assert.equal(runs, 0);
  for (const answer of [false, null, { ok: false }, 'yes', 1]) {
    const r = harness().registry;
    r.register('ops.pause', { available: () => answer, execute: () => { runs++; } });
    assert.equal((await r.invoke('ops.pause', {})).invoked, false, `available() answering ${JSON.stringify(answer)} ran the action`);
  }
  assert.equal(runs, 0);
});

// 7
await check('an orphaned page (the extension reloaded) starts nothing', async () => {
  let alive = true;
  const { registry } = harness({ contextAlive: () => alive });
  let runs = 0;
  registry.register('ops.pause', { execute: () => { runs++; } });
  alive = false;
  assert.equal((await registry.invoke('ops.pause', { source: 'shortcut' })).reason, REGISTRY.REFUSAL.ORPHANED);
  assert.equal(registry.blocked('ops.pause'), REGISTRY.REFUSAL.ORPHANED);
  assert.equal(runs, 0);
});

// 8
await check('a failing action ends in error and releases its lock after the cool-down', async () => {
  const { registry, timers, flush } = harness();
  registry.register('ops.dataSharing', { execute: () => { throw new Error('provider said no'); }, cooldownMs: 2500 });
  const outcome = await registry.invoke('ops.dataSharing', { source: 'menu' });
  assert.equal(outcome.invoked, true);
  assert.equal(registry.state('ops.dataSharing').status, 'error');
  assert.equal(timers[0].ms, 2500);
  assert.equal(registry.blocked('ops.dataSharing'), REGISTRY.REFUSAL.BUSY);
  flush();
  assert.equal(registry.blocked('ops.dataSharing'), null);
  assert.equal(registry.state('ops.dataSharing').status, 'idle');
});

await check('no cool-down is no lock: the next press runs at once', async () => {
  const { registry, timers } = harness();
  let runs = 0;
  registry.register('levant.toggleOverlay', { execute: () => { runs++; }, cooldownMs: 0 });
  await registry.invoke('levant.toggleOverlay', { source: 'shortcut' });
  assert.equal(timers.length, 0, 'a zero cool-down still waited for a timer');
  assert.equal(registry.blocked('levant.toggleOverlay'), null);
  await registry.invoke('levant.toggleOverlay', { source: 'shortcut' });
  assert.equal(runs, 2);
});

// 9
await check('every state change reaches every surface; the action owns its own text', async () => {
  const { registry, flush } = harness();
  const seen = [];
  registry.subscribe((id, state) => seen.push(`${id}:${state.status}:${state.text || ''}`));
  registry.register('ops.syncLevant', { execute: (ctx) => { ctx.status('loading', 'reading'); ctx.status('success', 'done'); } });
  await registry.invoke('ops.syncLevant', { source: 'menu' });
  flush();
  // The lock taken is announced (still idle), then the run, then the release.
  assert.deepEqual(seen, ['ops.syncLevant:idle:', 'ops.syncLevant:loading:', 'ops.syncLevant:loading:reading', 'ops.syncLevant:success:done', 'ops.syncLevant:idle:']);
});

// 10
await check('one page world shares one registry', async () => {
  delete globalThis.__levantActionRegistry;
  const a = REGISTRY.shared({ catalog: CATALOG });
  const b = REGISTRY.shared({ catalog: CATALOG });
  assert.equal(a, b);
  delete globalThis.__levantActionRegistry;
});

// ---- semantic availability vs. transient locks (0.10.1) ----------------------

const ACCOUNT_WRITES = ['ops.executeAll', 'ops.syncLevant', 'ops.pause', 'ops.reactivate', 'ops.dataSharing', 'ops.billingContact'];

/** The account page's actions as the owner had them: one refuses on its own (already active). */
function accountPage(options = {}) {
  const h = harness(options);
  const ran = [];
  for (const id of ACCOUNT_WRITES) {
    h.registry.register(id, {
      available: id === 'ops.reactivate' ? () => ({ ok: false, reason: 'already_active', message: 'active' }) : () => true,
      execute: (options.execute && options.execute[id]) || (() => { ran.push(id); }),
      cooldownMs: id === 'ops.billingContact' ? 2500 : 3000,
    });
  }
  h.registry.register('ops.copyReport', { execute: () => { ran.push('ops.copyReport'); }, cooldownMs: 2000 });
  // What a surface would draw at each broadcast: the live lock of every button.
  const drawn = [];
  h.registry.subscribe(() => drawn.push(Object.fromEntries(ACCOUNT_WRITES.concat('ops.copyReport').map((id) => [id, h.registry.blocked(id)]))));
  return Object.assign(h, { ran, drawn });
}

for (const source of ['shortcut', 'overlay', 'menu']) {
  await check(`the owner's case from the ${source}: a billing contact's cool-down blocks live, is never stored as availability, and ends by itself`, async () => {
    const { registry, timers, ran, drawn } = accountPage();
    const outcome = await registry.invoke('ops.billingContact', { source });
    assert.equal(outcome.invoked, true);
    assert.equal(timers.length, 1, 'the billing cool-down is not running');
    // The workspace reads the page again NOW, inside the cool-down.
    const display = {};
    for (const id of ACCOUNT_WRITES.concat('ops.copyReport')) display[id] = await registry.semanticAvailability(id, { phase: 'display' });
    for (const id of ACCOUNT_WRITES.filter((x) => x !== 'ops.reactivate').concat('ops.copyReport')) {
      assert.deepEqual(display[id], { ok: true, reason: null, message: null }, `${id}: the cool-down was stored as its availability`);
    }
    assert.equal(display['ops.reactivate'].reason, 'already_active', 'the real refusal was lost');
    // Meanwhile the lock is real: blocked live, and a direct press runs nothing.
    assert.equal(registry.blocked('ops.billingContact'), REGISTRY.REFUSAL.BUSY);
    for (const id of ACCOUNT_WRITES.filter((x) => x !== 'ops.billingContact')) assert.equal(registry.blocked(id), REGISTRY.REFUSAL.GROUP_BUSY, id);
    assert.equal(registry.blocked('ops.copyReport'), null, 'the report was blocked by an account write');
    assert.equal((await registry.invoke('ops.pause', { source: 'shortcut' })).reason, REGISTRY.REFUSAL.GROUP_BUSY);
    assert.equal((await registry.invoke('ops.billingContact', { source: 'shortcut' })).reason, REGISTRY.REFUSAL.BUSY);
    assert.equal((await registry.invoke('ops.copyReport', { source: 'menu' })).invoked, true);
    // The billing cool-down ends: no read, no refresh — the release is broadcast and every account lock is gone in it.
    timers.shift().fn();
    const last = drawn[drawn.length - 1];
    for (const id of ACCOUNT_WRITES) assert.equal(last[id], null, `${id} still drawn as blocked after the cool-down`);
    // The report only ever waited on its own run.
    assert.equal(last['ops.copyReport'], REGISTRY.REFUSAL.BUSY);
    timers.shift().fn();
    assert.equal(registry.blocked('ops.copyReport'), null);
    assert.equal((await registry.invoke('ops.pause', { source })).invoked, true);
    assert.deepEqual(ran, ['ops.billingContact', 'ops.copyReport', 'ops.pause']);
  });
}

await check('every way out releases the account group, and says so', async () => {
  const ends = {
    success: () => {},
    thrown: () => { throw new Error('boom'); },
    provider_refused: (ctx) => { ctx.status('error', 'refused'); },
    cancelled: () => ({ cancelled: true }),
  };
  for (const [name, execute] of Object.entries(ends)) {
    for (const id of ACCOUNT_WRITES.filter((x) => x !== 'ops.reactivate')) {
      const { registry, timers, drawn } = accountPage({ execute: { [id]: execute } });
      const other = id === 'ops.pause' ? 'ops.syncLevant' : 'ops.pause';
      assert.equal((await registry.invoke(id, { source: 'shortcut' })).invoked, true, `${name}/${id}`);
      assert.equal(registry.blocked(other), REGISTRY.REFUSAL.GROUP_BUSY, `${name}/${id}: no cool-down`);
      timers.shift().fn();
      assert.equal(registry.blocked(other), null, `${name}/${id}: the group is stuck`);
      assert.equal(registry.blocked(id), null, `${name}/${id}: the action is stuck`);
      assert.equal(drawn[drawn.length - 1][other], null, `${name}/${id}: the release was not broadcast`);
    }
  }
  // Refused before it ran: nothing waits for a cool-down, and the release is broadcast at once.
  const { registry, timers, drawn } = accountPage();
  assert.equal((await registry.invoke('ops.reactivate', { source: 'overlay' })).reason, 'already_active');
  assert.equal(timers.length, 0);
  assert.equal(registry.blocked('ops.pause'), null);
  assert.ok(drawn.length >= 2, 'taking and giving back the lock were not broadcast');
  assert.equal(drawn[drawn.length - 1]['ops.pause'], null);
  assert.equal(drawn[0]['ops.pause'], REGISTRY.REFUSAL.GROUP_BUSY, 'the lock taken to ask was not broadcast');
});

await check('a lock is broadcast the moment it is taken, before the action\'s own check has answered', async () => {
  const gate = deferred();
  const h = harness();
  h.registry.register('ops.syncLevant', { available: () => gate.promise.then(() => true), execute: () => {} });
  h.registry.register('ops.pause', { execute: () => {} });
  const seen = [];
  h.registry.subscribe(() => seen.push(h.registry.blocked('ops.pause')));
  const running = h.registry.invoke('ops.syncLevant', { source: 'menu' });
  assert.deepEqual(seen, [REGISTRY.REFUSAL.GROUP_BUSY]);
  gate.resolve();
  await running;
  h.flush();
  assert.equal(seen[seen.length - 1], null);
});

// ---- the catalog ----------------------------------------------------------

// Removed from every surface, not merely hidden: old saved shortcuts cannot
// restore a provider write and direct registry invocation is refused as well.
await check('no automated plan-change action or revived legacy shortcut', async () => {
  const plans = CATALOG.entries.filter((entry) => /plan|product|subscription|package|باقة/i.test(entry.id + ' ' + (S[entry.labelKey] || '')));
  assert.deepEqual(plans, []);
  assert.equal(CATALOG.get('ops.planChange'), null);
  const saved = globalThis.OPS_SHORTCUTS.read({version: 1, enabled: true, bindings: {'ops.planChange': 'Alt+Shift+KeyZ', 'ops.syncLevant': 'Alt+Shift+KeyS'}}, CATALOG);
  assert.equal(Object.hasOwn(saved.bindings, 'ops.planChange'), false);
  assert.equal(saved.bindings['ops.syncLevant'], 'Alt+Shift+KeyS');
  assert.equal(globalThis.OPS_SHORTCUTS.setBinding(saved, 'ops.planChange', 'Alt+Shift+KeyZ', CATALOG).reason, 'unknown_action');
  const {registry} = harness();
  let writes = 0;
  assert.throws(() => registry.register('ops.planChange', {execute: () => { writes++; }}), /unknown action/);
  const result = await registry.invoke('ops.planChange');
  assert.deepEqual(result, { invoked: false, reason: REGISTRY.REFUSAL.UNKNOWN });
  assert.equal(writes, 0);
  assert.equal(CATALOG.get('ops.changePlan'), null);
  assert.equal(CATALOG.get('__proto__'), null);
  assert.equal(CATALOG.get('constructor'), null);
});

await check('every action has unique id, Arabic label and description, and a known scope and risk', async () => {
  const ids = new Set();
  for (const entry of CATALOG.entries) {
    assert.ok(!ids.has(entry.id), `duplicate ${entry.id}`);
    ids.add(entry.id);
    assert.ok(typeof S[entry.labelKey] === 'string' && /[؀-ۿ]|LEVANT/.test(S[entry.labelKey]), `${entry.id} has no label`);
    assert.ok(typeof S[entry.descriptionKey] === 'string' && S[entry.descriptionKey].length > 5, `${entry.id} has no description`);
    assert.ok(['account', 'login', 'auth', 'ui'].includes(entry.scope), entry.id);
    assert.ok(['read', 'levant', 'write', 'destructive'].includes(entry.risk), entry.id);
    assert.ok(Object.isFrozen(entry), `${entry.id} can be changed at runtime`);
  }
  assert.ok(Object.isFrozen(CATALOG.entries));
});

await check('only account actions are offered in the panel, and the login-wide export never is', async () => {
  for (const entry of CATALOG.entries) {
    if (entry.overlay) assert.equal(entry.scope, 'account', `${entry.id} is in the panel`);
  }
  assert.equal(CATALOG.get('ops.exportAccounts').overlay, false);
  assert.equal(CATALOG.get('starlink.logout').overlay, false);
});

await check('«تحليل الاستهلاك» is an account read: in the panel, in no write group, with no default key', async () => {
  const entry = CATALOG.get('ops.usageAnalysis');
  assert.ok(entry, 'the usage analysis is not in the catalog');
  assert.deepEqual(
    { scope: entry.scope, risk: entry.risk, overlay: entry.overlay, shortcut: entry.shortcut, exclusive: entry.exclusive },
    { scope: 'account', risk: 'read', overlay: true, shortcut: '', exclusive: null },
  );
  assert.equal(S[entry.labelKey], '📊 تحليل الاستهلاك');
});

await check('every Starlink or LEVANT write on the account shares one exclusive group', async () => {
  for (const entry of CATALOG.entries.filter((e) => e.scope === 'account' && e.risk !== 'read')) {
    assert.equal(entry.exclusive, CATALOG.ACCOUNT_OPS, entry.id);
  }
  assert.equal(CATALOG.get('ops.pause').risk, 'destructive');
  assert.equal(CATALOG.get('ops.reactivate').risk, 'destructive');
});

await check('the default shortcuts are valid, distinct, and none is a known browser key', async () => {
  const K = globalThis.OPS_SHORTCUTS;
  const seen = new Map();
  for (const entry of CATALOG.shortcutEligible()) {
    if (!entry.shortcut) continue;
    const valid = K.validate(entry.shortcut);
    assert.ok(valid.ok, `${entry.id}: ${entry.shortcut}`);
    assert.equal(valid.combo, entry.shortcut, `${entry.id} is not stored in its one spelling`);
    assert.ok(!seen.has(entry.shortcut), `${entry.id} and ${seen.get(entry.shortcut)} share ${entry.shortcut}`);
    seen.set(entry.shortcut, entry.id);
    assert.equal(K.reservedName(entry.shortcut), null, `${entry.id} defaults onto ${K.reservedName(entry.shortcut)}`);
  }
  assert.equal(CATALOG.get('starlink.logout').shortcut, null, 'logout must not be one keystroke away');
});

if (failures.length > 0) {
  console.error(`\n${failures.length} action-registry case(s) failed`);
  process.exit(1);
}

console.log(`\n${passed} cases passed`);
