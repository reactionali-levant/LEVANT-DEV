/*
 * Keyboard shortcuts for the registered actions.
 *
 * ## A shortcut is a key POSITION, not a character
 *
 * A combination is stored as its modifiers and `KeyboardEvent.code` —
 * `Alt+Shift+KeyS` — never `event.key`. `code` names the physical key, so the
 * same press means the same action under an Arabic and an English layout
 * (where `key` would be «س» or `s`), and Option on a Mac, which turns `key`
 * into `ß`, changes nothing. Modifiers are read from the event's own flags and
 * written in one fixed order, so one combination has one spelling.
 *
 * ## It never fires while somebody types
 *
 * Not for a key event a page script dispatched (`isTrusted`), not in an
 * input, textarea, select or anything editable (through shadow roots too),
 * not during IME composition, not on auto-repeat, not on a bare modifier, not
 * on AltGr, not while one of this extension's dialogs is open.
 * One press is one `registry.invoke()` — the same door the menu uses, so a
 * shortcut reaches every confirmation the menu does and nothing else.
 *
 * ## What it cannot know
 *
 * The browser and the operating system keep shortcuts of their own, and a page
 * cannot list them. `RESERVED` is the handful known to collide; an assignment
 * on one is saved with a warning, never claimed to be safe. Duplicates within
 * LEVANT are refused outright.
 *
 * Settings live in `chrome.storage.local` under their own key, versioned,
 * beside — never inside — anything the pairing writes. Only the options page
 * writes them; a content script reads.
 *
 * The pure half (everything but `install`) is executed under Node by
 * `tests/Support/ops-shortcuts.mjs`.
 */
(() => {
  const STORAGE_KEY = 'levantShortcutSettings';
  const VERSION = 1;

  /** Storage order. One combination, one spelling. */
  const MODIFIERS = ['Ctrl', 'Alt', 'Shift', 'Meta'];
  const KEY_CODE = /^(Key[A-Z]|Digit[0-9])$/;
  const MODIFIER_CODES = new Set([
    'ShiftLeft', 'ShiftRight', 'ControlLeft', 'ControlRight', 'AltLeft', 'AltRight',
    'MetaLeft', 'MetaRight', 'OSLeft', 'OSRight', 'CapsLock', 'Fn', 'FnLock',
  ]);

  /*
   * Known collisions, for a warning only. Chrome's own Alt+Shift keys (focus
   * the toolbar, the bookmarks bar, an inactive dialog, the feedback form),
   * the Alt menu keys on Windows and Linux, and the tab/window keys every
   * platform reserves. Not a complete list, and the options page says so.
   */
  const RESERVED = Object.freeze({
    'Alt+Shift+KeyT': 'Chrome: شريط الأدوات',
    'Alt+Shift+KeyB': 'Chrome: شريط الإشارات',
    'Alt+Shift+KeyA': 'Chrome: النوافذ غير النشطة',
    'Alt+Shift+KeyI': 'Chrome: نموذج الملاحظات',
    'Alt+KeyF': 'Chrome: القائمة',
    'Alt+KeyE': 'Chrome: القائمة',
    'Alt+KeyD': 'Chrome: شريط العنوان',
    'Ctrl+KeyT': 'Chrome: تبويب جديد',
    'Ctrl+KeyW': 'Chrome: إغلاق التبويب',
    'Ctrl+KeyN': 'Chrome: نافذة جديدة',
    'Ctrl+KeyR': 'Chrome: إعادة التحميل',
    'Ctrl+KeyL': 'Chrome: شريط العنوان',
    'Ctrl+KeyD': 'Chrome: إشارة مرجعية',
    'Ctrl+KeyP': 'Chrome: الطباعة',
    'Ctrl+KeyS': 'Chrome: حفظ الصفحة',
    'Ctrl+KeyF': 'Chrome: البحث',
    'Ctrl+KeyC': 'النسخ',
    'Ctrl+KeyV': 'اللصق',
    'Ctrl+KeyX': 'القص',
    'Ctrl+KeyA': 'تحديد الكل',
    'Ctrl+KeyZ': 'التراجع',
    'Ctrl+Shift+KeyT': 'Chrome: إعادة فتح تبويب',
    'Ctrl+Shift+KeyW': 'Chrome: إغلاق النافذة',
    'Ctrl+Shift+KeyN': 'Chrome: نافذة خفية',
    'Ctrl+Shift+KeyQ': 'Chrome: الخروج',
    'Ctrl+Shift+KeyI': 'Chrome: أدوات المطوّر',
    'Ctrl+Shift+KeyJ': 'Chrome: وحدة التحكم',
    'Ctrl+Shift+KeyB': 'Chrome: شريط الإشارات',
    'Ctrl+Shift+KeyDelete': 'Chrome: مسح البيانات',
    'Meta+KeyQ': 'macOS: إنهاء',
    'Meta+KeyW': 'macOS: إغلاق',
    'Meta+KeyT': 'Chrome: تبويب جديد',
    'Meta+KeyN': 'Chrome: نافذة جديدة',
    'Meta+KeyH': 'macOS: إخفاء',
    'Meta+KeyM': 'macOS: تصغير',
    'Meta+KeyR': 'Chrome: إعادة التحميل',
    'Meta+KeyL': 'Chrome: شريط العنوان',
    'Meta+KeyC': 'النسخ',
    'Meta+KeyV': 'اللصق',
    'Meta+KeyX': 'القص',
    'Meta+KeyA': 'تحديد الكل',
    'Meta+KeyZ': 'التراجع',
    'Ctrl+Alt+KeyT': 'Linux: الطرفية',
    'Ctrl+Alt+KeyL': 'Linux: قفل الشاشة',
  });

  // ---- one combination ------------------------------------------------------

  /** `{mods: Set<string>, code: string}` from a stored string, or null. */
  function parse(combo) {
    if (typeof combo !== 'string' || combo === '') return null;
    const parts = combo.split('+');
    const code = parts.pop();
    if (!KEY_CODE.test(code)) return null;
    const mods = new Set();
    for (const part of parts) {
      if (!MODIFIERS.includes(part) || mods.has(part)) return null;
      mods.add(part);
    }
    return { mods, code };
  }

  /** The one spelling of a combination, or null when it is not one. */
  function normalize(combo) {
    const parsed = parse(combo);
    if (!parsed) return null;
    return [...MODIFIERS.filter((m) => parsed.mods.has(m)), parsed.code].join('+');
  }

  /**
   * The combination a key press spells, or null when it spells none: a bare
   * modifier, a key outside A-Z/0-9, or AltGr (a character, not a command).
   */
  function fromEvent(event) {
    if (!event || typeof event.code !== 'string') return null;
    if (MODIFIER_CODES.has(event.code) || !KEY_CODE.test(event.code)) return null;
    if (typeof event.getModifierState === 'function' && event.getModifierState('AltGraph')) return null;
    const mods = [];
    if (event.ctrlKey) mods.push('Ctrl');
    if (event.altKey) mods.push('Alt');
    if (event.shiftKey) mods.push('Shift');
    if (event.metaKey) mods.push('Meta');
    return [...mods, event.code].join('+');
  }

  /**
   * May this be a shortcut at all? A letter or digit with Ctrl, Alt or Meta —
   * Shift alone is a capital letter, and a bare key is typing.
   *
   * @returns {{ok: true, combo: string} | {ok: false, reason: 'invalid'}}
   */
  function validate(combo) {
    const normal = normalize(combo);
    if (!normal) return { ok: false, reason: 'invalid' };
    const { mods } = parse(normal);
    if (!mods.has('Ctrl') && !mods.has('Alt') && !mods.has('Meta')) return { ok: false, reason: 'invalid' };
    return { ok: true, combo: normal };
  }

  function platformOf(nav) {
    const n = nav || (typeof navigator !== 'undefined' ? navigator : {});
    const hint = String((n.userAgentData && n.userAgentData.platform) || n.platform || '').toLowerCase();
    if (hint.includes('mac')) return 'mac';
    if (hint.includes('win')) return 'windows';
    return 'linux';
  }

  /** For people: `⌥⇧S` on a Mac, `Alt+Shift+S` elsewhere. Storage is never this. */
  function format(combo, platform) {
    const parsed = parse(combo);
    if (!parsed) return '';
    const key = parsed.code.replace(/^Key|^Digit/, '');
    if (platform === 'mac') {
      const glyph = { Ctrl: '⌃', Alt: '⌥', Shift: '⇧', Meta: '⌘' };
      return ['Ctrl', 'Alt', 'Shift', 'Meta'].filter((m) => parsed.mods.has(m)).map((m) => glyph[m]).join('') + key;
    }
    const name = { Ctrl: 'Ctrl', Alt: 'Alt', Shift: 'Shift', Meta: platform === 'windows' ? 'Win' : 'Super' };
    return [...MODIFIERS.filter((m) => parsed.mods.has(m)).map((m) => name[m]), key].join('+');
  }

  const reservedName = (combo) => RESERVED[normalize(combo)] || null;

  // ---- the set of bindings --------------------------------------------------

  /** Every eligible action's default, `null` where it has none. */
  function defaults(catalog) {
    const out = {};
    for (const entry of catalog.shortcutEligible()) out[entry.id] = entry.shortcut ? normalize(entry.shortcut) : null;
    return out;
  }

  /**
   * The stored settings, read defensively: an unknown version, a binding for
   * an action that no longer exists or a malformed combination falls back to
   * the default — never to a guess.
   */
  function read(stored, catalog) {
    const base = defaults(catalog);
    if (!stored || typeof stored !== 'object' || stored.version !== VERSION) {
      return { version: VERSION, enabled: true, bindings: base };
    }
    const bindings = Object.assign({}, base);
    const saved = stored.bindings && typeof stored.bindings === 'object' ? stored.bindings : {};
    for (const id of Object.keys(base)) {
      if (!Object.prototype.hasOwnProperty.call(saved, id)) continue;
      if (saved[id] === null) bindings[id] = null;
      else {
        const valid = validate(saved[id]);
        if (valid.ok) bindings[id] = valid.combo;
      }
    }
    // A stored file that collides with itself (two actions, one press) is not
    // trusted for it: the action whose DEFAULT it is keeps it, every other
    // loses it. One press never reaches two actions.
    for (const [combo, ids] of Object.entries(conflictsIn(bindings))) {
      for (const id of ids) if (base[id] !== combo) bindings[id] = null;
    }
    return { version: VERSION, enabled: stored.enabled !== false, bindings };
  }

  /** `{combo: [ids…]}` for every combination more than one action holds. */
  function conflictsIn(bindings) {
    const byCombo = {};
    for (const [id, combo] of Object.entries(bindings)) {
      if (!combo) continue;
      (byCombo[combo] = byCombo[combo] || []).push(id);
    }
    return Object.fromEntries(Object.entries(byCombo).filter(([, ids]) => ids.length > 1));
  }

  /**
   * Assign (or, with null, disable) one action's combination.
   *
   * @returns {{ok: true, settings: object, warning: (string|null)}
   *          | {ok: false, reason: 'unknown_action'|'invalid'|'duplicate', conflictWith?: string}}
   */
  function setBinding(settings, id, combo, catalog) {
    const entry = catalog.get(id);
    if (!entry || entry.shortcut === null) return { ok: false, reason: 'unknown_action' };
    const bindings = Object.assign({}, settings.bindings);
    if (combo === null) {
      bindings[id] = null;
      return { ok: true, settings: Object.assign({}, settings, { bindings }), warning: null };
    }
    const valid = validate(combo);
    if (!valid.ok) return { ok: false, reason: 'invalid' };
    const other = Object.keys(bindings).find((key) => key !== id && bindings[key] === valid.combo);
    if (other) return { ok: false, reason: 'duplicate', conflictWith: other };
    bindings[id] = valid.combo;
    return { ok: true, settings: Object.assign({}, settings, { bindings }), warning: reservedName(valid.combo) };
  }

  function reset(catalog) {
    return { version: VERSION, enabled: true, bindings: defaults(catalog) };
  }

  /** The action a combination is bound to, or null. */
  function actionFor(settings, combo) {
    if (!settings || !settings.enabled || !combo) return null;
    for (const [id, bound] of Object.entries(settings.bindings)) if (bound === combo) return id;
    return null;
  }

  // ---- when not to listen ---------------------------------------------------

  const TEXT_ROLES = new Set(['textbox', 'searchbox', 'combobox', 'spinbutton']);

  /**
   * Is the key going into something a person types in? The event's composed
   * path, so an input inside a shadow root counts as an input.
   */
  function isTypingContext(event) {
    const path = typeof event.composedPath === 'function' ? event.composedPath() : [event.target];
    for (const node of path) {
      if (!node || node.nodeType !== 1) continue;
      const tag = String(node.tagName || '').toUpperCase();
      if (tag === 'INPUT' || tag === 'TEXTAREA' || tag === 'SELECT') return true;
      if (node.isContentEditable === true) return true;
      const editable = typeof node.getAttribute === 'function' ? node.getAttribute('contenteditable') : null;
      if (editable !== null && editable !== 'false') return true;
      const role = typeof node.getAttribute === 'function' ? node.getAttribute('role') : null;
      if (role && TEXT_ROLES.has(role)) return true;
    }
    return false;
  }

  /** Every reason a key press is not a shortcut, before its combination is read. */
  function shouldIgnore(event) {
    // A key event the PAGE dispatched reaches this listener too; only a key
    // a person pressed may start an operation.
    if (!event || event.isTrusted !== true || event.defaultPrevented) return true;
    if (event.repeat) return true;
    if (event.isComposing || event.keyCode === 229) return true;
    if (MODIFIER_CODES.has(event.code)) return true;
    return isTypingContext(event);
  }

  // ---- the listener ---------------------------------------------------------

  /**
   * The key handler, pure enough to test: `getSettings()` and
   * `isSuspended()` are asked on every press, so a change in the options page
   * or an open dialog takes effect at once.
   */
  function createHandler({ registry, getSettings, isSuspended, onInvoke }) {
    return (event) => {
      if (shouldIgnore(event)) return false;
      if (isSuspended && isSuspended()) return false;
      const id = actionFor(getSettings(), fromEvent(event));
      if (!id || !registry.isRegistered(id)) return false;
      // Claimed: the page does not also act on it.
      event.preventDefault();
      event.stopPropagation();
      onInvoke(id);
      return true;
    };
  }

  /**
   * Install the one listener this page world gets. A second call — the auth
   * helper and the operations menu share the world — installs nothing.
   */
  function install({ catalog, registry, isSuspended, onInvoke }) {
    if (globalThis.__levantShortcutsInstalled) return globalThis.__levantShortcutsInstalled;
    let settings = reset(catalog);
    const load = async () => {
      try {
        const bag = await chrome.storage.local.get(STORAGE_KEY);
        settings = read(bag && bag[STORAGE_KEY], catalog);
      } catch {
        settings = reset(catalog);
      }
    };
    void load();
    try {
      chrome.storage.onChanged.addListener((changes, area) => {
        if (area === 'local' && changes && Object.prototype.hasOwnProperty.call(changes, STORAGE_KEY)) {
          settings = read(changes[STORAGE_KEY].newValue, catalog);
        }
      });
    } catch {}
    const handler = createHandler({ registry, getSettings: () => settings, isSuspended, onInvoke });
    window.addEventListener('keydown', handler, true);
    globalThis.__levantShortcutsInstalled = { settings: () => settings, platform: platformOf() };
    return globalThis.__levantShortcutsInstalled;
  }

  globalThis.OPS_SHORTCUTS = {
    STORAGE_KEY,
    VERSION,
    RESERVED,
    parse,
    normalize,
    fromEvent,
    validate,
    platformOf,
    format,
    reservedName,
    defaults,
    read,
    conflictsIn,
    setBinding,
    reset,
    actionFor,
    isTypingContext,
    shouldIgnore,
    createHandler,
    install,
  };
})();
