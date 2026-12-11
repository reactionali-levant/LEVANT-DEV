/*
 * LEVANT on a Starlink account page — the employee's working screen.
 *
 * ## Full screen, or a button
 *
 * Starlink is the authenticated runtime underneath; LEVANT is what the
 * employee works in. On the account page LEVANT fills the viewport by default.
 * «تصغير» reveals Starlink and leaves one small «LEVANT ↑» button that brings
 * it back. There is no third, half-open state. The choice lives in memory:
 * entering the account page again opens LEVANT again, so it is never
 * forgotten in a corner.
 *
 * ## Two views
 *
 * «التشغيل» is what an employee needs while working the account: what needs
 * attention first (a suspension, a registration requirement, an outage, a
 * scheduled stop), the lines as cards when there are several, LEVANT's record
 * and Starlink's billing, the line's service and device, and the actions.
 * «التفاصيل» holds what is looked up rather than worked from — payment
 * history, the plans on offer, the device's health, the account's users,
 * the profile and service address, the order count — each read only when
 * its tab is opened.
 *
 * Everything drawn comes from `OPS_WORKSPACE_MODEL`; this file decides
 * nothing about what a value means. Buttons are the registry's actions,
 * invoked exactly as the menu invokes them, a person's click only — never a
 * second copy of an operation. «⋯» in the top bar holds the login-wide ones
 * (export, sign out), so the page's own floating hamburger and power button
 * have nothing to do while LEVANT is the screen (ops.js hides them).
 *
 * ## A phone
 *
 * At 720px and below the top bar is an explicit grid — identity and «⋯»;
 * the two views; Starlink's and LEVANT's states; refresh and minimize — kept
 * at the top while the one screen scrolls under it. Cards are one column,
 * a label sits over its value below 480px, a details table scrolls sideways
 * inside its own box, the details tabs are one sideways row, «⋯» opens as a
 * bottom sheet, and the device's safe areas are kept clear.
 *
 * ## How it is drawn
 *
 * One host element per page world, a CLOSED shadow root, styles adopted into
 * it, built with createElement and textContent only. The root keeps
 * Starlink's CSS out and LEVANT's in; it is not a place for a secret, and the
 * bearer token never leaves the worker. It sits one layer BELOW this
 * extension's own dialogs, toast and menu, so a confirmation always shows.
 *
 * Exercised in Chromium by `tests/Support/ops-overlay-browser.mjs`.
 */
(() => {
  const HOST_ID = 'levant-overlay-host';

  const DETAIL_LABEL = {
    payments: 'overlay_tab_payments',
    plans: 'overlay_tab_plans',
    device: 'overlay_tab_device',
    users: 'overlay_tab_users',
    contact: 'overlay_tab_contact',
    orders: 'overlay_tab_orders',
    usage: 'overlay_tab_usage',
  };

  const CSS = `
    :host { all: initial; }
    * { box-sizing: border-box; }
    /* A display rule below must never resurrect an element the shell hid —
       the empty line strip did, live, on Starlink's page. */
    [hidden] { display: none !important; }
    button { font: inherit; color: inherit; }
    :focus-visible { outline: 2px solid #5eead4; outline-offset: 2px; }

    .app { position: fixed; inset: 0; z-index: 2147483646; display: flex; flex-direction: column;
      background: #0b0f14; color: #e5e7eb; direction: rtl;
      padding-inline: env(safe-area-inset-left) env(safe-area-inset-right);
      font: 14px/1.55 system-ui, -apple-system, "Segoe UI", Tahoma, sans-serif; overscroll-behavior: contain; }

    /* Nothing of the page sits over this bar any more: the mail helper's code
       button is on Starlink's Settings page only (0.10.4), and the strip once
       left for it is gone. */
    /* flex: none — a bar that shrinks in the column lets its own rows spill
       over the cards below it, under a background that no longer reaches. */
    .topbar { position: relative; z-index: 3; flex: none; display: flex; align-items: center; gap: 14px;
      padding: calc(10px + env(safe-area-inset-top)) 22px 10px; min-height: 60px;
      border-bottom: 1px solid #1f2937; background: #0f141b; flex-wrap: wrap; }
    .brand { font-weight: 800; letter-spacing: .12em; color: #5eead4; font-size: 16px; }
    .identity { display: flex; flex-direction: column; min-width: 0; padding-inline-start: 14px;
      border-inline-start: 1px solid #1f2937; }
    .identity .title { font-weight: 700; font-size: 18px; unicode-bidi: plaintext; }
    .identity .sub { color: #9ca3af; font-size: 12.5px; unicode-bidi: plaintext; white-space: nowrap;
      overflow: hidden; text-overflow: ellipsis; max-width: 40vw; }
    .state { border-radius: 999px; padding: 2px 12px; font-size: 13px; font-weight: 700; border: 1px solid #263241; white-space: nowrap; }
    .state.ok { color: #86efac; border-color: #166534; background: #052e16; }
    .state.warn { color: #fcd34d; border-color: #854d0e; background: #2a1d05; }
    .state.danger { color: #fca5a5; border-color: #991b1b; background: #2a0a0a; }
    .tabs { display: flex; gap: 4px; background: #111827; border: 1px solid #263241; border-radius: 10px; padding: 3px; }
    .tab { background: transparent; border: 0; border-radius: 8px; padding: 5px 14px; cursor: pointer; color: #cbd5e1; }
    .tab[aria-selected="true"] { background: #1f2937; color: #f8fafc; font-weight: 700; }
    .chips { display: flex; gap: 8px; margin-inline-start: auto; flex-wrap: wrap; }
    .chip { display: inline-flex; align-items: center; gap: 6px; border: 1px solid #263241; border-radius: 999px;
      padding: 3px 10px; font-size: 12.5px; color: #cbd5e1; background: #111827; }
    .chip::before { content: ""; flex: none; width: 7px; height: 7px; border-radius: 50%; background: #64748b; }
    .chip.ok::before { background: #22c55e; } .chip.warn::before { background: #f59e0b; }
    .chip.warn { color: #fde68a; border-color: #854d0e; }
    .chip .src { color: #94a3b8; }
    .tools { display: flex; gap: 8px; }
    .tool { background: #111827; border: 1px solid #263241; border-radius: 8px; padding: 6px 12px; cursor: pointer; }
    .tool:hover { background: #1f2937; }
    .tool.primary { border-color: #0f766e; }

    /* «⋯»: what belongs to the whole login, not this account — a popover
       here, a bottom sheet on a phone. */
    .more { position: relative; }
    .more-trigger { min-width: 40px; font-size: 18px; line-height: 1; padding: 6px 10px; }
    .more-trigger[aria-expanded="true"] { background: #1f2937; border-color: #2dd4bf; }
    .more-backdrop { position: fixed; inset: 0; z-index: 4; background: transparent; }
    .more-menu { position: absolute; inset-block-start: calc(100% + 6px); inset-inline-end: 0; z-index: 5; min-width: 230px;
      display: grid; gap: 4px; padding: 6px; background: #0f141b; border: 1px solid #263241; border-radius: 12px;
      box-shadow: 0 14px 32px rgba(0,0,0,.5); }
    .more-head { display: none; }
    .more-item { display: block; width: 100%; text-align: start; background: transparent; border: 0; border-radius: 8px;
      padding: 10px 12px; min-height: 40px; cursor: pointer; }
    .more-item:hover:not(:disabled) { background: #1f2937; }
    .more-item:disabled { opacity: .5; cursor: not-allowed; }
    .more-item.danger { color: #fca5a5; }

    .alerts { display: grid; gap: 8px; padding: 12px 22px 0; }
    .alert { border-radius: 12px; padding: 10px 14px; border: 1px solid; display: flex; gap: 10px; align-items: baseline; flex-wrap: wrap; }
    .alert.warn { background: #2a1d05; border-color: #854d0e; color: #fde68a; }
    .alert.danger { background: #2a0a0a; border-color: #991b1b; color: #fecaca; }
    .alert strong { white-space: nowrap; }
    /* Starlink and LEVANT side by side in a plan alert: label, then value. */
    .alert dl { flex-basis: 100%; grid-template-columns: max-content minmax(0, 1fr); gap: 4px 14px; }
    .alert .alert-footer { flex-basis: 100%; opacity: .85; }
    .alert dt { color: inherit; opacity: .8; } .alert dd { font-weight: 700; }

    .lines { display: grid; grid-template-columns: repeat(auto-fill, minmax(230px, 1fr)); gap: 10px; padding: 12px 22px 0; }
    .lines .label { grid-column: 1 / -1; color: #fbbf24; font-weight: 700; }
    .line { background: #111827; border: 1px solid #263241; border-radius: 12px; padding: 10px 12px; cursor: pointer;
      text-align: start; display: grid; gap: 2px; min-width: 0; }
    .line .plan { font-weight: 700; }
    .line .meta { color: #9ca3af; font-size: 12.5px; direction: ltr; unicode-bidi: isolate; text-align: end;
      white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
    .line[aria-pressed="true"] { border-color: #2dd4bf; background: #0f2a2a; box-shadow: 0 0 0 1px #2dd4bf inset; }
    .line .badge { justify-self: start; font-size: 12px; border-radius: 999px; padding: 0 8px; border: 1px solid #263241; }
    .line .badge.ok { color: #86efac; } .line .badge.warn { color: #fcd34d; } .line .badge.danger { color: #fca5a5; }

    .main { flex: 1; overflow: auto; overscroll-behavior: contain; padding: 14px 22px calc(28px + env(safe-area-inset-bottom));
      display: grid; grid-template-columns: minmax(0, 1fr) minmax(0, 1fr) minmax(270px, 340px); gap: 16px;
      align-content: start; align-items: start; }
    @media (max-width: 1100px) { .main { grid-template-columns: minmax(0, 1fr) minmax(0, 1fr); } .ops { grid-column: 1 / -1; } }
    @media (max-width: 720px) { .main { grid-template-columns: minmax(0, 1fr); } }
    .col { display: grid; gap: 16px; align-content: start; min-width: 0; }

    .card { background: #111827; border: 1px solid #1f2937; border-radius: 14px; padding: 14px 16px; min-width: 0; }
    .card h2 { margin: 0 0 10px; font-size: 15px; font-weight: 700; color: #f1f5f9; display: flex; align-items: center; gap: 8px; }
    .card h2 .src { font-weight: 500; font-size: 11.5px; color: #94a3b8; border: 1px solid #263241;
      border-radius: 999px; padding: 1px 8px; }
    .card .note { color: #fbbf24; font-size: 13px; margin: 0 0 8px; }
    dl { display: grid; grid-template-columns: max-content minmax(0, 1fr); gap: 7px 16px; margin: 0; }
    dt { color: #94a3b8; } dd { margin: 0; overflow-wrap: anywhere; unicode-bidi: plaintext; text-align: start; }
    dd.missing { color: #6b7280; } dd.unreadable { color: #fca5a5; } dd.hidden { color: #94a3b8; font-style: italic; }
    dd.loading { color: #64748b; } dd.pending { color: #fbbf24; } dd.alert { color: #fcd34d; font-weight: 700; }

    .actions { display: grid; gap: 8px; }
    .action { display: block; width: 100%; text-align: start; background: #0f172a; color: #f8fafc;
      border: 1px solid #263241; border-inline-start: 3px solid #2dd4bf; border-radius: 10px; padding: 10px 12px; cursor: pointer; }
    .action.destructive { border-inline-start-color: #f97316; }
    .action:hover:not(:disabled) { background: #16213a; }
    .action:disabled { opacity: .5; cursor: not-allowed; }
    .action.loading { background: #1f2937; cursor: wait; } .action.success { border-color: #16a34a; } .action.error { border-color: #dc2626; }
    .action .kbd { float: inline-end; color: #94a3b8; font-size: 11.5px; direction: ltr; unicode-bidi: isolate; }
    /* A reason can be several lines: a plan request that moved names both plans. */
    .action .why { display: block; font-size: 12px; color: #fbbf24; margin-top: 3px; white-space: pre-line; }
    .action .why.wait { color: #94a3b8; }
    .action .now { display: block; font-size: 12px; color: #94a3b8; margin-top: 3px; }
    .action .now.ok { color: #86efac; } .action .now.warn { color: #fcd34d; }
    /* A key nobody can press on a touch screen is not shown on one. */
    @media (max-width: 720px), (hover: none), (pointer: coarse) { .action .kbd { display: none; } }

    .details { flex: 1; overflow: auto; overscroll-behavior: contain; padding: 16px 22px calc(28px + env(safe-area-inset-bottom));
      display: grid; grid-template-columns: 210px minmax(0, 1fr); gap: 16px; align-items: start; }
    .dnav { display: grid; gap: 6px; }
    .dnav button { text-align: start; background: #111827; border: 1px solid #263241; border-radius: 10px; padding: 8px 12px; cursor: pointer; }
    .dnav button[aria-selected="true"] { border-color: #2dd4bf; background: #0f2a2a; font-weight: 700; }
    /* A table scrolls sideways inside its own box; the page never does. */
    .table-scroll { overflow-x: auto; overscroll-behavior-x: contain; max-width: 100%; }
    table { width: 100%; border-collapse: collapse; }
    th, td { text-align: start; padding: 8px 10px; border-bottom: 1px solid #1f2937; vertical-align: top; unicode-bidi: plaintext; }
    th { color: #94a3b8; font-weight: 600; font-size: 13px; white-space: nowrap; }
    td:first-child { white-space: nowrap; }
    tr.danger td { color: #fca5a5; } tr.ok td:first-child { color: #86efac; }
    .muted { color: #94a3b8; }
    /* «تحليل الاستهلاك»: the verdict in the panel's own three tones — the
       colours of the state badge and the alerts, never a palette of its own. */
    .verdict { border-radius: 12px; padding: 12px 14px; border: 1px solid; margin: 0 0 12px; display: grid; gap: 4px; }
    .verdict strong { font-size: 16px; }
    .verdict.ok { color: #86efac; border-color: #166534; background: #052e16; }
    .verdict.warn { color: #fde68a; border-color: #854d0e; background: #2a1d05; }
    .verdict.danger { color: #fecaca; border-color: #991b1b; background: #2a0a0a; }
    .analysis-figures { margin-top: 12px; }

    .pill { position: fixed; inset-block-end: calc(16px + env(safe-area-inset-bottom)); inset-inline-end: 16px; z-index: 2147483646;
      background: #0f141b; color: #5eead4; border: 1px solid #0f766e; border-radius: 999px; padding: 7px 16px; min-height: 40px;
      font: 700 13px/1.4 system-ui, -apple-system, "Segoe UI", Tahoma, sans-serif; letter-spacing: .08em;
      cursor: pointer; box-shadow: 0 6px 18px rgba(0,0,0,.35); direction: rtl; }
    .pill:hover { background: #111c26; }
    @media (prefers-reduced-motion: reduce) { * { transition: none !important; } }

    /* A phone: ONE scroll surface — the whole screen — under a top bar that
       stays put. The page's floating buttons are not drawn here at all
       (ops.js), so nothing needs the 168px of padding this used to end
       with; the content clears the device's own bottom edge instead. */
    @media (max-width: 720px) {
      .app { overflow-y: auto; overflow-x: hidden; }
      .main, .details { flex: none; overflow: visible; }
      .topbar { position: sticky; top: 0; display: grid; align-items: center; gap: 8px 10px; min-height: 0;
        grid-template-columns: auto minmax(0, 1fr) auto auto;
        grid-template-areas: "brand identity state more" "tabs tabs tabs tabs" "chips chips chips chips" "tools tools tools tools";
        padding: calc(8px + env(safe-area-inset-top)) 12px 10px; }
      .brand { grid-area: brand; font-size: 14px; }
      .identity { grid-area: identity; padding-inline-start: 10px; }
      .identity .title { font-size: 16px; }
      .identity .sub { white-space: normal; max-width: none; overflow-wrap: anywhere; }
      .state { grid-area: state; }
      .more { grid-area: more; }
      .more-trigger { min-width: 44px; min-height: 44px; }
      .tabs { grid-area: tabs; display: grid; grid-template-columns: 1fr 1fr; }
      .tab { min-height: 40px; }
      .chips { grid-area: chips; margin: 0; display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); }
      .chip { min-width: 0; border-radius: 10px; line-height: 1.35; }
      .tools { grid-area: tools; display: grid; grid-template-columns: 1fr 1fr; }
      .tool { min-height: 44px; }
      .alerts { padding: 12px 12px 0; }
      .alert strong { white-space: normal; }
      .lines { padding: 12px 12px 0; grid-template-columns: minmax(0, 1fr); }
      .main { padding: 12px 12px calc(24px + env(safe-area-inset-bottom)); }
      .action { min-height: 48px; padding: 12px 14px; }
      .details { grid-template-columns: minmax(0, 1fr); padding: 12px 12px calc(24px + env(safe-area-inset-bottom)); }
      .dnav { display: flex; gap: 6px; overflow-x: auto; overscroll-behavior-x: contain; scrollbar-width: thin; padding-bottom: 2px; }
      .dnav button { flex: none; white-space: nowrap; min-height: 44px; }
      td { white-space: nowrap; } td:last-child { white-space: normal; min-width: 160px; }
      .more-backdrop { background: rgba(0,0,0,.55); }
      .more-menu { position: fixed; inset-inline: 0; inset-block-start: auto; inset-block-end: 0; min-width: 0;
        border-radius: 16px 16px 0 0; gap: 6px; padding: 12px 12px calc(14px + env(safe-area-inset-bottom)); }
      .more-head { display: flex; align-items: center; justify-content: space-between; padding: 2px 4px 6px; font-weight: 700; }
      .more-item { min-height: 48px; font-size: 15px; border: 1px solid #263241; background: #111827; }
    }
    /* A phone on its side: the bar would take the screen — let it scroll away. */
    @media (max-width: 720px) and (max-height: 520px) { .topbar { position: static; } }
    @media (max-width: 480px) {
      dl, .alert dl { grid-template-columns: minmax(0, 1fr); gap: 1px; }
      dd { margin-bottom: 8px; }
    }
  `;

  /**
   * @param {{strings: object, registry: object, invoke: function(string): void,
   *          refresh: function(): void, chooseLine: function(string): void,
   *          openDetails: function(string): void, closeDetails: function(): void,
   *          shortcutLabel: function(string): string,
   *          overflow: string[],
   *          onToggle: function(boolean, boolean): void}} io
   *   `onToggle(minimized, byPerson)`; `overflow` the registry ids «⋯» offers
   */
  function createPanel(io) {
    const S = io.strings;
    const M = globalThis.OPS_WORKSPACE_MODEL;
    const host = document.createElement('div');
    host.id = HOST_ID;
    const shadow = host.attachShadow({ mode: 'closed' });
    try {
      const sheet = new CSSStyleSheet();
      sheet.replaceSync(CSS);
      shadow.adoptedStyleSheets = [sheet];
    } catch {
      const style = document.createElement('style');
      style.textContent = CSS;
      shadow.appendChild(style);
    }

    const el = (tag, className, text) => {
      const node = document.createElement(tag);
      if (className) node.className = className;
      if (text !== undefined && text !== null) node.textContent = text;
      return node;
    };
    const button = (className, text) => {
      const b = el('button', className, text);
      b.type = 'button';
      return b;
    };
    /** A person's click only — the page cannot click into a closed root, but nothing relies on that. */
    const onPress = (node, fn) => node.addEventListener('click', (event) => { if (event.isTrusted) fn(); });

    // Expanded by default: LEVANT is the screen.
    let minimized = false;
    let view = 'main';
    let detailTab = 'payments';
    let model = null;
    let detailModel = null;
    let available = {};
    const actionButtons = new Map();

    const pill = button('pill', S.overlay_collapsed);
    pill.setAttribute('aria-label', S.overlay_restore);
    onPress(pill, () => setMinimized(false, true));

    const app = el('div', 'app');
    app.setAttribute('role', 'region');
    app.setAttribute('aria-label', S.overlay_region);
    app.setAttribute('dir', 'rtl');
    app.setAttribute('lang', 'ar');
    app.tabIndex = -1;

    // ---- top bar ----
    const topbar = el('header', 'topbar');
    const brand = el('span', 'brand', S.overlay_title);
    const identity = el('div', 'identity');
    const idTitle = el('span', 'title');
    const idSub = el('span', 'sub');
    identity.append(idTitle, idSub);
    const stateBadge = el('span', 'state');
    stateBadge.hidden = true;
    const tabs = el('div', 'tabs');
    tabs.setAttribute('role', 'tablist');
    const mainTab = button('tab', S.overlay_view_main);
    const detailsTabButton = button('tab', S.overlay_view_details);
    for (const [b, which] of [[mainTab, 'main'], [detailsTabButton, 'details']]) {
      b.setAttribute('role', 'tab');
      onPress(b, () => setView(which));
      tabs.appendChild(b);
    }
    const chips = el('div', 'chips');
    const starlinkChip = el('span', 'chip');
    const levantChip = el('span', 'chip');
    starlinkChip.setAttribute('role', 'status');
    levantChip.setAttribute('role', 'status');
    levantChip.setAttribute('aria-live', 'polite');
    chips.append(starlinkChip, levantChip);
    const refresh = button('tool', S.overlay_refresh);
    onPress(refresh, () => io.refresh());
    const minimize = button('tool primary', S.overlay_minimize);
    minimize.title = S.overlay_minimize_hint;
    minimize.setAttribute('aria-label', S.overlay_minimize_hint);
    onPress(minimize, () => setMinimized(true, true));
    const tools = el('div', 'tools');
    tools.append(refresh, minimize);

    // «⋯» — the login-wide actions, through the registry like every other.
    const more = el('div', 'more');
    const moreButton = button('tool more-trigger', '⋯');
    moreButton.setAttribute('aria-label', S.overlay_more);
    moreButton.title = S.overlay_more;
    moreButton.setAttribute('aria-haspopup', 'menu');
    moreButton.setAttribute('aria-expanded', 'false');
    const moreBackdrop = el('div', 'more-backdrop');
    moreBackdrop.hidden = true;
    const moreMenu = el('div', 'more-menu');
    moreMenu.setAttribute('role', 'menu');
    moreMenu.setAttribute('aria-label', S.overlay_more);
    moreMenu.hidden = true;
    const moreHead = el('div', 'more-head');
    const moreClose = button('tool', S.overlay_more_close);
    moreHead.append(el('span', null, S.overlay_more), moreClose);
    moreMenu.appendChild(moreHead);
    const moreItems = new Map();
    for (const id of io.overflow || []) {
      const entry = io.registry.get(id);
      if (!entry) continue;
      const item = button('more-item' + (entry.risk === 'write' && entry.scope === 'login' ? ' danger' : ''), S[entry.labelKey] || id);
      item.setAttribute('role', 'menuitem');
      item.dataset.action = id;
      onPress(item, () => {
        setMoreOpen(false, false);
        io.invoke(id);
      });
      moreItems.set(id, item);
      moreMenu.appendChild(item);
    }
    more.append(moreButton, moreBackdrop, moreMenu);
    onPress(moreButton, () => setMoreOpen(!moreOpen, false));
    onPress(moreBackdrop, () => setMoreOpen(false, true));
    onPress(moreClose, () => setMoreOpen(false, true));

    topbar.append(brand, identity, stateBadge, tabs, chips, tools, more);

    // ---- operations view ----
    const alertBox = el('div', 'alerts');
    alertBox.setAttribute('role', 'alert');
    const lineBar = el('div', 'lines');
    lineBar.setAttribute('role', 'group');
    lineBar.setAttribute('aria-label', S.overlay_lines_label);
    const main = el('div', 'main');
    const cards = new Map();
    for (const key of ['account', 'billing', 'service', 'device']) {
      const card = el('section', 'card');
      const heading = el('h2');
      const id = 'levant-card-' + key;
      heading.id = id;
      card.setAttribute('aria-labelledby', id);
      const note = el('p', 'note');
      const list = el('dl');
      card.append(heading, note, list);
      cards.set(key, { card, heading, note, list });
    }
    const ops = el('section', 'card ops');
    const opsHeading = el('h2', null, S.overlay_section_actions);
    opsHeading.id = 'levant-card-ops';
    ops.setAttribute('aria-labelledby', 'levant-card-ops');
    const actionList = el('div', 'actions');
    ops.append(opsHeading, actionList);
    // LEVANT's record and Starlink's billing; the line's service and device; the actions.
    const accountColumn = el('div', 'col');
    accountColumn.append(cards.get('account').card, cards.get('billing').card);
    const lineColumn = el('div', 'col');
    lineColumn.append(cards.get('service').card, cards.get('device').card);
    main.append(accountColumn, lineColumn, ops);
    const operationsView = el('div');
    operationsView.style.cssText = 'display:contents';
    operationsView.append(alertBox, lineBar, main);

    for (const entry of io.registry.list({ overlay: true })) {
      const b = button('action' + (entry.risk === 'destructive' ? ' destructive' : ''));
      b.dataset.action = entry.id;
      onPress(b, () => io.invoke(entry.id));
      actionButtons.set(entry.id, b);
      actionList.appendChild(b);
    }

    // ---- details view ----
    const detailsView = el('div', 'details');
    const dnav = el('nav', 'dnav');
    dnav.setAttribute('role', 'tablist');
    dnav.setAttribute('aria-label', S.overlay_view_details);
    const navButtons = new Map();
    for (const tab of M.DETAIL_TABS) {
      const b = button(null, S[DETAIL_LABEL[tab]]);
      b.setAttribute('role', 'tab');
      b.dataset.tab = tab;
      onPress(b, () => selectDetail(tab));
      navButtons.set(tab, b);
      dnav.appendChild(b);
    }
    const detailCard = el('section', 'card');
    const detailHeading = el('h2');
    detailHeading.id = 'levant-detail-heading';
    detailCard.setAttribute('aria-labelledby', 'levant-detail-heading');
    const detailBody = el('div');
    detailCard.append(detailHeading, detailBody);
    detailsView.append(dnav, detailCard);

    app.append(topbar, operationsView, detailsView);
    app.addEventListener('keydown', (event) => {
      if (event.key !== 'Escape' || !moreOpen) return;
      event.stopPropagation();
      setMoreOpen(false, true);
    });

    const root = el('div');
    shadow.appendChild(root);

    /*
     * A button is disabled for one of two reasons, kept apart on purpose.
     * `available` is what the action said about THIS page when it was last
     * read (semantic: no line picked, already active, LEVANT does not match)
     * and stays until the next read. `registry.blocked()` is asked at every
     * render (transient: this or another account write is running or cooling
     * down) and ends on its own — the registry broadcasts the release, and
     * this re-renders. A busy lock stored in `available` outlived its
     * cool-down and left every account button disabled until a refresh.
     */
    const REFUSAL = globalThis.OPS_ACTION_REGISTRY.REFUSAL;
    const transientWhy = (blocked) => (blocked === REFUSAL.BUSY || blocked === REFUSAL.GROUP_BUSY
      ? S.act_wait_current_operation
      : blocked === REFUSAL.ORPHANED ? S.act_refused_orphaned : S.act_refused_unavailable);

    function renderActions() {
      for (const [id, b] of actionButtons) {
        const entry = io.registry.get(id);
        const state = io.registry.state(id);
        const answer = available[id];
        b.replaceChildren();
        b.classList.remove('loading', 'success', 'error');
        if (state.status !== 'idle') b.classList.add(state.status);
        const kbd = io.shortcutLabel(id);
        if (kbd) b.appendChild(el('span', 'kbd', kbd));
        b.appendChild(document.createTextNode(state.text || S[entry.labelKey] || id));
        const blocked = io.registry.blocked(id);
        const refused = answer && !answer.ok;
        b.disabled = blocked !== null || refused || !answer;
        if (state.status === 'idle' && blocked !== null) b.appendChild(el('span', 'why wait', transientWhy(blocked)));
        else if (state.status === 'idle' && refused) b.appendChild(el('span', 'why', answer.message || S.act_refused_unavailable));
        // What the data-sharing action would change, without pressing it.
        if (id === 'ops.dataSharing' && model && model.dataSharing) {
          const now = el('span', 'now' + (model.dataSharing.tone ? ' ' + model.dataSharing.tone : ''),
            S.overlay_data_sharing_now.replace('{state}', model.dataSharing.text));
          b.appendChild(now);
        }
        b.title = S[entry.descriptionKey] || '';
      }
    }

    let moreOpen = false;
    /** «⋯» open or closed; closing by Escape, the backdrop or «إغلاق» gives the focus back to it. */
    function setMoreOpen(open, returnFocus) {
      moreOpen = open;
      moreMenu.hidden = !open;
      moreBackdrop.hidden = !open;
      moreButton.setAttribute('aria-expanded', String(open));
      if (open) {
        renderMore();
        clampMoreMenu();
        const first = [...moreItems.values()].find((b) => !b.disabled);
        if (first) first.focus();
      } else if (returnFocus) {
        moreButton.focus();
      }
    }

    /**
     * Keep the «⋯» popover on-screen. It is an absolutely-positioned menu
     * anchored to the «⋯» button, which can sit near a viewport edge; without
     * this it renders partly off-screen there and its sign-out item cannot be
     * clicked (the recurring SIGNOUT_FAILED, reported 2026-11-01). This measures
     * the menu once it has laid out and nudges any spilled edge back inside with
     * an 8px margin — position-agnostic, so it holds whatever the top bar's RTL
     * geometry, and it can only ever move the menu ONTO the screen. The ≤720px
     * bottom-sheet variant is already full-width/fixed and needs none.
     */
    function clampMoreMenu() {
      moreMenu.style.transform = '';
      if (window.matchMedia && window.matchMedia('(max-width: 720px)').matches) return;
      const raf = window.requestAnimationFrame || ((f) => setTimeout(f, 0));
      raf(() => {
        if (!moreOpen) return;
        const r = moreMenu.getBoundingClientRect();
        const pad = 8;
        let dx = 0;
        let dy = 0;
        if (r.right > window.innerWidth - pad) dx = (window.innerWidth - pad) - r.right;
        if (r.left + dx < pad) dx += pad - (r.left + dx);
        if (r.bottom > window.innerHeight - pad) dy = (window.innerHeight - pad) - r.bottom;
        if (r.top + dy < pad) dy += pad - (r.top + dy);
        if (dx || dy) moreMenu.style.transform = `translate(${Math.round(dx)}px, ${Math.round(dy)}px)`;
      });
    }

    function renderMore() {
      for (const [id, item] of moreItems) {
        const entry = io.registry.get(id);
        const state = io.registry.state(id);
        item.textContent = state.text || S[entry.labelKey] || id;
        item.disabled = io.registry.blocked(id) !== null;
        item.title = S[entry.descriptionKey] || '';
      }
    }

    function renderRows(list, rows) {
      list.replaceChildren();
      for (const item of rows) {
        list.appendChild(el('dt', null, item.label));
        list.appendChild(el('dd', item.value.kind === 'value' ? null : item.value.kind, item.value.text));
      }
    }

    function renderOperations() {
      if (!model) return;
      alertBox.replaceChildren();
      alertBox.hidden = model.alerts.length === 0;
      for (const alert of model.alerts) {
        const box = el('div', 'alert ' + alert.tone);
        box.append(el('strong', null, alert.title), el('span', null, alert.text));
        if (Array.isArray(alert.rows) && alert.rows.length) {
          const pairs = el('dl');
          for (const item of alert.rows) pairs.append(el('dt', null, item.label), el('dd', null, item.value || S.overlay_value_missing));
          box.appendChild(pairs);
        }
        if (alert.footer) box.appendChild(el('small', 'alert-footer', alert.footer));
        alertBox.appendChild(box);
      }

      lineBar.replaceChildren();
      lineBar.hidden = model.lines.length === 0;
      if (model.lines.length) {
        lineBar.appendChild(el('span', 'label', S.overlay_line_pick));
        for (const card of model.lines) {
          const b = button('line');
          b.setAttribute('aria-pressed', String(card.selected));
          b.setAttribute('aria-label', card.id + (card.label ? ' — ' + card.label : ''));
          b.append(el('span', 'plan', card.plan || S.overlay_value_missing));
          if (card.status) b.append(el('span', 'badge ' + card.tone, card.status));
          if (card.serial) b.append(el('span', 'meta', card.serial));
          b.append(el('span', 'meta', card.id));
          onPress(b, () => io.chooseLine(card.id));
          lineBar.appendChild(b);
        }
      }

      for (const section of model.sections) {
        const parts = cards.get(section.key);
        parts.heading.replaceChildren(
          document.createTextNode(S[section.titleKey]),
          el('span', 'src', S[section.source === 'levant' ? 'overlay_source_levant' : 'overlay_source_starlink']),
        );
        parts.note.hidden = !section.note;
        parts.note.textContent = section.note || '';
        if (section.key === 'account' && section.rows.length === 0) {
          renderRows(parts.list, [{ label: S.overlay_field_account_number, value: { kind: model.state === M.STATE.LOADING ? 'loading' : 'missing', text: model.state === M.STATE.LOADING ? S.overlay_value_loading : S.overlay_value_missing } }]);
        } else {
          renderRows(parts.list, section.rows);
        }
      }
    }

    function renderDetails() {
      for (const [tab, b] of navButtons) b.setAttribute('aria-selected', String(tab === detailTab));
      detailHeading.replaceChildren(document.createTextNode(S[DETAIL_LABEL[detailTab]]), el('span', 'src', S.overlay_source_starlink));
      detailBody.replaceChildren();
      const d = detailModel;
      if (!d) return;
      if (d.note) detailBody.appendChild(el('p', 'muted', d.note));
      if (d.state === 'table') {
        const scroller = el('div', 'table-scroll');
        const table = el('table');
        const head = el('tr');
        for (const c of d.columns) head.appendChild(el('th', null, c));
        const thead = el('thead');
        thead.appendChild(head);
        const tbody = el('tbody');
        for (const r of d.rows) {
          const tr = el('tr', r.tone && r.tone !== 'neutral' ? r.tone : null);
          for (const cell of r.cells) tr.appendChild(el('td', null, cell));
          tbody.appendChild(tr);
        }
        table.append(thead, tbody);
        scroller.appendChild(table);
        detailBody.appendChild(scroller);
      } else if (d.state === 'pairs') {
        const dl = el('dl');
        renderRows(dl, d.rows.map((r) => ({ label: r.label, value: { kind: 'value', text: r.value } })));
        detailBody.appendChild(dl);
      } else if (d.state === 'analysis') {
        // The verdict first, then the cycles it was read from, then the figures.
        const verdict = el('div', 'verdict ' + d.verdict.tone);
        verdict.setAttribute('role', 'status');
        verdict.append(el('strong', null, d.verdict.title), el('span', null, d.verdict.reason));
        detailBody.insertBefore(verdict, detailBody.firstChild);
        if (d.empty) {
          detailBody.appendChild(el('p', 'muted', d.empty));
        } else {
          const scroller = el('div', 'table-scroll');
          const table = el('table');
          const head = el('tr');
          for (const c of d.columns) head.appendChild(el('th', null, c));
          const thead = el('thead');
          thead.appendChild(head);
          const tbody = el('tbody');
          for (const r of d.rows) {
            const tr = el('tr', r.tone && r.tone !== 'neutral' ? r.tone : null);
            for (const cell of r.cells) tr.appendChild(el('td', null, cell));
            tbody.appendChild(tr);
          }
          table.append(thead, tbody);
          scroller.appendChild(table);
          detailBody.appendChild(scroller);
        }
        const figures = el('dl', 'analysis-figures');
        renderRows(figures, d.pairs.map((r) => ({ label: r.label, value: { kind: 'value', text: r.value } })));
        detailBody.appendChild(figures);
      } else {
        detailBody.appendChild(el('p', d.state === 'failed' ? 'note' : 'muted', d.text));
      }
    }

    function renderTop() {
      if (!model) return;
      idTitle.textContent = model.identity.title;
      idSub.textContent = [model.identity.subtitle, model.identity.acc].filter(Boolean).join(' · ');
      idSub.hidden = idSub.textContent === '';
      stateBadge.hidden = !model.serviceState;
      if (model.serviceState) {
        stateBadge.className = 'state ' + model.serviceState.tone;
        stateBadge.textContent = model.serviceState.text;
      }
      starlinkChip.className = 'chip ' + model.starlinkTone;
      starlinkChip.replaceChildren(el('span', 'src', 'Starlink'), document.createTextNode(model.starlinkStatus));
      levantChip.className = 'chip ' + model.tone;
      levantChip.replaceChildren(el('span', 'src', 'LEVANT'), document.createTextNode(model.levantStatus));
      mainTab.setAttribute('aria-selected', String(view === 'main'));
      detailsTabButton.setAttribute('aria-selected', String(view === 'details'));
    }

    function render() {
      root.replaceChildren(minimized ? pill : app);
      if (minimized) {
        if (moreOpen) setMoreOpen(false, false);
        return;
      }
      operationsView.hidden = view !== 'main';
      detailsView.hidden = view !== 'details';
      renderTop();
      if (view === 'main') {
        renderOperations();
        renderActions();
      } else {
        renderDetails();
      }
    }

    function setView(which) {
      if (view === which) return;
      view = which;
      render();
      if (view === 'details') io.openDetails(detailTab);
      else io.closeDetails();
    }

    function selectDetail(tab) {
      detailTab = tab;
      detailModel = null;
      render();
      // On a phone the tabs are one sideways row: the chosen one stays in view.
      const chosen = navButtons.get(tab);
      if (chosen && typeof chosen.scrollIntoView === 'function') chosen.scrollIntoView({ block: 'nearest', inline: 'nearest' });
      io.openDetails(tab);
    }

    function setMinimized(value, byPerson) {
      if (minimized === value) return;
      minimized = value;
      render();
      if (byPerson) (minimized ? pill : minimize).focus();
      io.onToggle(minimized, byPerson === true);
    }

    render();

    return {
      host,
      isMinimized: () => minimized,
      setMinimized,
      currentView: () => view,
      /** A new read is under way: say so, and offer nothing until it is done. */
      loading(lineContext) {
        model = M.viewModel({ snapshot: null, levant: null, lineContext: lineContext || null, serviceLineId: null, loading: true, strings: S });
        available = {};
        render();
      },
      show(nextModel, nextAvailable) {
        model = nextModel;
        if (nextAvailable) available = nextAvailable;
        render();
      },
      showDetails(tab, nextModel) {
        if (tab !== detailTab) return;
        detailModel = nextModel;
        if (!minimized && view === 'details') render();
      },
      /**
       * Show one details tab — what an action whose answer is a lookup
       * («تحليل الاستهلاك») does after it ran. LEVANT is brought back if it
       * was minimised; the tab's content comes from `io.openDetails`, which
       * draws what the action already read.
       */
      openDetail(tab) {
        if (!M.DETAIL_TABS.includes(tab)) return;
        if (minimized) setMinimized(false, false);
        view = 'details';
        detailTab = tab;
        detailModel = null;
        render();
        io.openDetails(tab);
      },
      /** Back to the operations view: arriving on a page starts there. */
      resetView() {
        view = 'main';
        detailModel = null;
        if (!minimized) render();
      },
      renderActions: () => {
        if (minimized) return;
        if (view === 'main') renderActions();
        if (moreOpen) renderMore();
      },
      /** Attach once. A host left by an orphaned copy of this script is replaced, never doubled. */
      mount() {
        if (host.isConnected) return;
        const stale = document.getElementById(HOST_ID);
        if (stale && stale !== host) stale.remove();
        (document.body || document.documentElement).appendChild(host);
      },
      unmount() {
        if (host.isConnected) host.remove();
      },
    };
  }

  globalThis.OPS_OVERLAY = { HOST_ID, createPanel };
})();
