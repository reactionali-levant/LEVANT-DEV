/**
 * Options page — keyboard shortcuts.
 *
 *   chrome.storage.local.levantShortcutSettings — {version, enabled, bindings}
 *
 * The one writer of that key. It is its own key, beside the pairing's and
 * never inside it: nothing here reads or writes the token. The rules — what a
 * combination is, what may be assigned, what collides — are `OPS_SHORTCUTS`'s,
 * the same module the Starlink pages listen with, so this page cannot save a
 * binding the listener would read differently.
 */
(() => {
  const S = EXT_STRINGS;
  const C = OPS_ACTION_CATALOG;
  const K = OPS_SHORTCUTS;
  const platform = K.platformOf(navigator);
  const el = (id) => document.getElementById(id);

  let settings = K.reset(C);
  let recording = null;

  const SCOPE_LABEL = {
    account: S.options_shortcuts_scope_account,
    login: S.options_shortcuts_scope_login,
    auth: S.options_shortcuts_scope_auth,
    ui: S.options_shortcuts_scope_ui,
  };

  function status(message, tone) {
    const node = el('shortcuts-status');
    node.textContent = message || '';
    node.className = 'status' + (tone ? ' ' + tone : '');
  }

  function node(tag, text, className) {
    const n = document.createElement(tag);
    if (text !== undefined && text !== null) n.textContent = text;
    if (className) n.className = className;
    return n;
  }

  function render() {
    el('shortcuts-enabled').checked = settings.enabled;
    const body = el('shortcuts-rows');
    body.replaceChildren();
    for (const entry of C.shortcutEligible()) {
      const row = document.createElement('tr');
      const name = node('th', S[entry.labelKey] || entry.id);
      name.scope = 'row';
      name.appendChild(node('span', SCOPE_LABEL[entry.scope] || '', 'scope'));
      row.appendChild(name);

      const combo = settings.bindings[entry.id];
      const cell = document.createElement('td');
      if (recording === entry.id) cell.appendChild(node('span', S.options_shortcuts_recording, 'recording'));
      else if (combo) cell.appendChild(node('kbd', K.format(combo, platform)));
      else cell.appendChild(node('span', S.options_shortcuts_none, 'none'));
      row.appendChild(cell);

      const tools = node('td', null, 'tools');
      const change = node('button', S.options_shortcuts_change, 'link');
      change.type = 'button';
      change.setAttribute('aria-label', `${S.options_shortcuts_change}: ${S[entry.labelKey] || entry.id}`);
      change.addEventListener('click', () => startRecording(entry.id));
      const clear = node('button', S.options_shortcuts_clear, 'link');
      clear.type = 'button';
      clear.disabled = !combo;
      clear.setAttribute('aria-label', `${S.options_shortcuts_clear}: ${S[entry.labelKey] || entry.id}`);
      clear.addEventListener('click', () => apply(entry.id, null));
      tools.append(change, clear);
      row.appendChild(tools);
      body.appendChild(row);
    }
  }

  async function persist(next, message, tone) {
    try {
      await chrome.storage.local.set({ [K.STORAGE_KEY]: next });
      settings = next;
      status(message || S.options_shortcuts_saved, tone || 'ok');
    } catch {
      status(S.options_shortcuts_save_failed, 'error');
    }
    render();
  }

  function apply(id, combo) {
    const result = K.setBinding(settings, id, combo, C);
    if (!result.ok) {
      if (result.reason === 'duplicate') {
        const other = C.get(result.conflictWith);
        status(S.options_shortcuts_duplicate.replace('{action}', other ? S[other.labelKey] : result.conflictWith), 'error');
      } else {
        status(S.options_shortcuts_invalid, 'error');
      }
      render();
      return;
    }
    const warning = result.warning ? S.options_shortcuts_reserved.replace('{name}', result.warning) : null;
    void persist(result.settings, warning, warning ? 'warn' : 'ok');
  }

  function startRecording(id) {
    recording = id;
    status('', null);
    render();
  }

  // While recording, the next real combination is the answer; Escape cancels.
  document.addEventListener('keydown', (event) => {
    if (!recording) return;
    if (event.key === 'Escape') {
      event.preventDefault();
      recording = null;
      render();
      return;
    }
    if (event.repeat) return;
    const combo = K.fromEvent(event);
    if (!combo) return; // a bare modifier: keep listening
    event.preventDefault();
    const id = recording;
    recording = null;
    apply(id, combo);
  }, true);

  el('shortcuts-enabled').addEventListener('change', (event) => {
    void persist(Object.assign({}, settings, { enabled: event.target.checked }));
  });
  el('shortcuts-reset').addEventListener('click', () => {
    recording = null;
    void persist(K.reset(C));
  });

  el('shortcuts-title').textContent = S.options_shortcuts_title;
  el('shortcuts-intro').textContent = S.options_shortcuts_intro;
  el('shortcuts-enabled-label').textContent = S.options_shortcuts_enabled;
  el('shortcuts-col-action').textContent = S.options_shortcuts_action;
  el('shortcuts-col-combo').textContent = S.options_shortcuts_combo;
  el('shortcuts-reset').textContent = S.options_shortcuts_reset;
  el('shortcuts-layout-note').textContent = S.options_shortcuts_layout_note;
  el('shortcuts-os-note').textContent = S.options_shortcuts_os_note;

  (async () => {
    try {
      const bag = await chrome.storage.local.get(K.STORAGE_KEY);
      settings = K.read(bag && bag[K.STORAGE_KEY], C);
    } catch {
      settings = K.reset(C);
    }
    render();
  })();
})();
