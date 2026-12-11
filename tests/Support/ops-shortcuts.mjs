/*
 * Keyboard shortcuts, executed rather than read.
 *
 * Pinned here: a combination is the key's POSITION (`code`) with its
 * modifiers in one order, so an Arabic layout, an English layout and Option
 * on a Mac all mean the same press; nothing fires while somebody types, during
 * composition, on auto-repeat, on a bare modifier or AltGr, while a dialog is
 * open, or with shortcuts switched off; one press is one invoke; a duplicate is
 * refused naming the other action; stored settings that are malformed,
 * outdated or self-colliding fall back rather than guess; and a destructive
 * action pressed from the keyboard reaches its own confirmation.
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

const K = globalThis.OPS_SHORTCUTS;
const CATALOG = globalThis.OPS_ACTION_CATALOG;
const REGISTRY = globalThis.OPS_ACTION_REGISTRY;
assert.ok(K && CATALOG && REGISTRY, 'a module did not publish its global');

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

/** A key press as Chrome reports it, on whatever the event says it went to. */
function press(code, mods = {}, extra = {}) {
  const target = extra.target || { nodeType: 1, tagName: 'DIV', isContentEditable: false, getAttribute: () => null };
  const event = {
    code,
    key: extra.key || code.replace(/^Key|^Digit/, '').toLowerCase(),
    ctrlKey: !!mods.ctrl,
    altKey: !!mods.alt,
    shiftKey: !!mods.shift,
    metaKey: !!mods.meta,
    repeat: !!extra.repeat,
    isTrusted: extra.isTrusted !== false,
    isComposing: !!extra.isComposing,
    keyCode: extra.keyCode || 65,
    defaultPrevented: false,
    stopped: false,
    getModifierState: (name) => name === 'AltGraph' && !!extra.altGraph,
    composedPath: () => extra.path || [target],
    target,
    preventDefault() { this.defaultPrevented = true; },
    stopPropagation() { this.stopped = true; },
  };
  return event;
}

const element = (tagName, attributes = {}, isContentEditable = false) => ({
  nodeType: 1,
  tagName,
  isContentEditable,
  getAttribute: (name) => (name in attributes ? attributes[name] : null),
});

function handlerWith({ settings = K.reset(CATALOG), suspended = false, registered = ['ops.syncLevant', 'ops.pause'] } = {}) {
  const registry = REGISTRY.create({ catalog: CATALOG, setTimer: () => {} });
  for (const id of registered) registry.register(id, { execute: () => {} });
  const invoked = [];
  const handle = K.createHandler({
    registry,
    getSettings: () => settings,
    isSuspended: () => suspended,
    onInvoke: (id) => invoked.push(id),
  });
  return { handle, invoked };
}

await check('one combination has one spelling, whatever order it was written in', () => {
  assert.equal(K.normalize('Shift+Alt+KeyS'), 'Alt+Shift+KeyS');
  assert.equal(K.normalize('Meta+Shift+Ctrl+Alt+Digit7'), 'Ctrl+Alt+Shift+Meta+Digit7');
  for (const bad of ['', 'KeyS+Alt', 'Alt+Alt+KeyS', 'Alt+s', 'Alt+Shift+Space', 'Hyper+KeyS', 'Alt+Shift+F5', null, 42]) {
    assert.equal(K.normalize(bad), null, JSON.stringify(bad));
  }
});

await check('the key is its position: Arabic, English and Option on a Mac are the same press', () => {
  const english = press('KeyS', { alt: true, shift: true }, { key: 'S' });
  const arabic = press('KeyS', { alt: true, shift: true }, { key: 'س' });
  const macOption = press('KeyS', { alt: true, shift: true }, { key: 'Í' });
  for (const event of [english, arabic, macOption]) assert.equal(K.fromEvent(event), 'Alt+Shift+KeyS');
  // And a different key that types the same character is a different press.
  assert.notEqual(K.fromEvent(press('KeyA', { alt: true, shift: true }, { key: 'S' })), 'Alt+Shift+KeyS');
});

await check('a bare modifier, an unsupported key and AltGr spell no combination', () => {
  for (const code of ['ShiftLeft', 'AltRight', 'ControlLeft', 'MetaLeft', 'CapsLock', 'Space', 'Enter', 'F5', 'ArrowUp']) {
    assert.equal(K.fromEvent(press(code, { alt: true, shift: true })), null, code);
  }
  assert.equal(K.fromEvent(press('KeyE', { ctrl: true, alt: true }, { altGraph: true })), null);
});

await check('a shortcut needs Ctrl, Alt or Meta; Shift alone is a capital letter', () => {
  assert.equal(K.validate('Shift+KeyS').ok, false);
  assert.equal(K.validate('KeyS').ok, false);
  assert.equal(K.validate('Ctrl+Digit3').ok, true);
  assert.equal(K.validate('Meta+Shift+KeyK').combo, 'Shift+Meta+KeyK');
});

await check('it is shown the way each platform writes it, and stored one way', () => {
  assert.equal(K.format('Alt+Shift+KeyS', 'mac'), '⌥⇧S');
  assert.equal(K.format('Ctrl+Alt+Shift+Meta+Digit4', 'mac'), '⌃⌥⇧⌘4');
  assert.equal(K.format('Alt+Shift+KeyS', 'windows'), 'Alt+Shift+S');
  assert.equal(K.format('Meta+KeyK', 'windows'), 'Win+K');
  assert.equal(K.format('Meta+KeyK', 'linux'), 'Super+K');
  assert.equal(K.platformOf({ userAgentData: { platform: 'macOS' } }), 'mac');
  assert.equal(K.platformOf({ platform: 'Win32' }), 'windows');
  assert.equal(K.platformOf({ platform: 'Linux x86_64' }), 'linux');
});

await check('typing is never a shortcut: inputs, text areas, selects, editable and textbox roles, through a shadow root', () => {
  const contexts = [
    element('INPUT'), element('TEXTAREA'), element('SELECT'),
    element('DIV', {}, true), element('DIV', { contenteditable: 'true' }), element('DIV', { contenteditable: '' }),
    element('DIV', { role: 'textbox' }), element('DIV', { role: 'combobox' }), element('DIV', { role: 'searchbox' }),
  ];
  for (const target of contexts) {
    const { handle, invoked } = handlerWith();
    const event = press('KeyS', { alt: true, shift: true }, { target });
    assert.equal(handle(event), false, target.tagName);
    assert.equal(event.defaultPrevented, false, 'a key typed into a field was swallowed');
    assert.deepEqual(invoked, []);
  }
  // An input inside a shadow root: the event's target is the host, the path names the input.
  const host = element('MY-WIDGET');
  const { handle, invoked } = handlerWith();
  handle(press('KeyS', { alt: true, shift: true }, { target: host, path: [element('INPUT'), host] }));
  assert.deepEqual(invoked, []);
  // The control: the same press on the page itself does run.
  const page = handlerWith();
  assert.equal(page.handle(press('KeyS', { alt: true, shift: true })), true);
  assert.deepEqual(page.invoked, ['ops.syncLevant']);
});

await check('a key event the page dispatched is never a shortcut', () => {
  const { handle, invoked } = handlerWith();
  const forged = press('KeyP', { alt: true, shift: true }, { isTrusted: false });
  assert.equal(handle(forged), false);
  assert.equal(forged.defaultPrevented, false);
  assert.deepEqual(invoked, []);
});

await check('composition, IME and auto-repeat are never a shortcut', () => {
  for (const extra of [{ isComposing: true }, { keyCode: 229 }, { repeat: true }]) {
    const { handle, invoked } = handlerWith();
    assert.equal(handle(press('KeyS', { alt: true, shift: true }, extra)), false, JSON.stringify(extra));
    assert.deepEqual(invoked, []);
  }
});

await check('one press is one invoke; a held key is still one', () => {
  const { handle, invoked } = handlerWith();
  handle(press('KeyS', { alt: true, shift: true }));
  for (let i = 0; i < 20; i++) handle(press('KeyS', { alt: true, shift: true }, { repeat: true }));
  assert.deepEqual(invoked, ['ops.syncLevant']);
});

await check('only a bound combination is claimed; anything else reaches the page untouched', () => {
  const { handle, invoked } = handlerWith();
  const unbound = press('KeyQ', { alt: true, shift: true });
  assert.equal(handle(unbound), false);
  assert.equal(unbound.defaultPrevented, false);
  assert.equal(unbound.stopped, false);
  const bound = press('KeyS', { alt: true, shift: true });
  handle(bound);
  assert.equal(bound.defaultPrevented, true);
  assert.deepEqual(invoked, ['ops.syncLevant']);
  // A combination bound to an action this page did not register is not claimed.
  const notHere = press('KeyG', { alt: true, shift: true });
  assert.equal(handle(notHere), false);
  assert.equal(notHere.defaultPrevented, false);
});

await check('switched off, nothing fires; a disabled action is unbound', () => {
  const off = handlerWith({ settings: Object.assign(K.reset(CATALOG), { enabled: false }) });
  off.handle(press('KeyS', { alt: true, shift: true }));
  assert.deepEqual(off.invoked, []);

  const cleared = K.setBinding(K.reset(CATALOG), 'ops.syncLevant', null, CATALOG);
  assert.equal(cleared.ok, true);
  const none = handlerWith({ settings: cleared.settings });
  none.handle(press('KeyS', { alt: true, shift: true }));
  assert.deepEqual(none.invoked, []);
});

await check('while one of this extension\'s dialogs is open, a key press is never a second operation', () => {
  const { handle, invoked } = handlerWith({ suspended: true });
  handle(press('KeyS', { alt: true, shift: true }));
  assert.deepEqual(invoked, []);
});

await check('a duplicate is refused, naming the action that holds it', () => {
  const settings = K.reset(CATALOG);
  const result = K.setBinding(settings, 'ops.pause', 'Shift+Alt+KeyS', CATALOG);
  assert.deepEqual(result, { ok: false, reason: 'duplicate', conflictWith: 'ops.syncLevant' });
  // The same combination on its own action is no conflict.
  assert.equal(K.setBinding(settings, 'ops.syncLevant', 'Alt+Shift+KeyS', CATALOG).ok, true);
});

await check('an invalid combination or an ineligible action is refused; a known browser key is saved with a warning', () => {
  const settings = K.reset(CATALOG);
  assert.equal(K.setBinding(settings, 'ops.pause', 'Shift+KeyP', CATALOG).reason, 'invalid');
  assert.equal(K.setBinding(settings, 'starlink.logout', 'Alt+Shift+KeyO', CATALOG).reason, 'unknown_action');
  assert.equal(K.setBinding(settings, 'ops.changePlan', 'Alt+Shift+KeyO', CATALOG).reason, 'unknown_action');
  const reserved = K.setBinding(settings, 'ops.pause', 'Alt+Shift+KeyT', CATALOG);
  assert.equal(reserved.ok, true);
  assert.ok(reserved.warning && reserved.warning.includes('Chrome'));
  // Nothing was changed in place.
  assert.equal(settings.bindings['ops.pause'], 'Alt+Shift+KeyP');
});

await check('reset restores every default and switches shortcuts back on', () => {
  const custom = K.setBinding(Object.assign(K.reset(CATALOG), { enabled: false }), 'ops.pause', 'Alt+Shift+KeyO', CATALOG).settings;
  const reset = K.reset(CATALOG);
  assert.notDeepEqual(custom, reset);
  assert.deepEqual(reset.bindings, K.defaults(CATALOG));
  assert.equal(reset.enabled, true);
  assert.equal(reset.version, K.VERSION);
});

await check('stored settings are read defensively: version, unknown ids, malformed and self-colliding bindings', () => {
  const defaults = K.defaults(CATALOG);
  assert.deepEqual(K.read(null, CATALOG).bindings, defaults);
  assert.deepEqual(K.read({ version: 99, enabled: false, bindings: { 'ops.pause': null } }, CATALOG).bindings, defaults);
  const read = K.read({
    version: K.VERSION,
    enabled: false,
    bindings: {
      'ops.pause': null,
      'ops.dataSharing': 'not a combo',
      'ops.changePlan': 'Alt+Shift+KeyO',
      'starlink.logout': 'Alt+Shift+KeyO',
      'ops.exportAccounts': 'Shift+Alt+KeyE',
    },
  }, CATALOG);
  assert.equal(read.enabled, false);
  assert.equal(read.bindings['ops.pause'], null);
  assert.equal(read.bindings['ops.dataSharing'], defaults['ops.dataSharing']);
  assert.equal(read.bindings['ops.exportAccounts'], 'Alt+Shift+KeyE');
  assert.ok(!('ops.changePlan' in read.bindings));
  assert.ok(!('starlink.logout' in read.bindings));

  // Two actions on one press: the one whose default it is keeps it, the other loses it.
  const collided = K.read({ version: K.VERSION, enabled: true, bindings: { 'ops.pause': 'Alt+Shift+KeyS' } }, CATALOG);
  assert.equal(collided.bindings['ops.syncLevant'], 'Alt+Shift+KeyS');
  assert.equal(collided.bindings['ops.pause'], null);
  assert.deepEqual(K.conflictsIn(collided.bindings), {});
  const both = K.read({ version: K.VERSION, enabled: true, bindings: { 'ops.pause': 'Alt+Shift+KeyO', 'ops.dataSharing': 'Alt+Shift+KeyO' } }, CATALOG);
  assert.equal(both.bindings['ops.pause'], null);
  assert.equal(both.bindings['ops.dataSharing'], null);
});

await check('a destructive action pressed from the keyboard reaches its own confirmation, and a cancel writes nothing', async () => {
  const registry = REGISTRY.create({ catalog: CATALOG, setTimer: () => {} });
  const asked = [];
  const writes = [];
  registry.register('ops.pause', {
    execute: async (ctx) => {
      // The same execute the menu runs: it asks first.
      const confirmed = await (async () => { asked.push(ctx.source); return false; })();
      if (confirmed) writes.push('DELETE cancel-service');
    },
  });
  const pending = [];
  const handle = K.createHandler({
    registry,
    getSettings: () => K.reset(CATALOG),
    isSuspended: () => false,
    onInvoke: (id) => pending.push(registry.invoke(id, { source: 'shortcut' })),
  });
  handle(press('KeyP', { alt: true, shift: true }));
  await Promise.all(pending);
  assert.deepEqual(asked, ['shortcut']);
  assert.deepEqual(writes, []);
});

if (failures.length > 0) {
  console.error(`\n${failures.length} shortcut case(s) failed`);
  process.exit(1);
}

console.log(`\n${passed} cases passed`);
