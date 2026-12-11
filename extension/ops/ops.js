(() => {
  if (window.__slrcInjected) return;
  window.__slrcInjected = true;

  /*
   * The one way this file talks to LEVANT.
   *
   * Every backend call goes through the service worker, which is the only
   * context that holds the paired bearer token. This content script never sees
   * it and cannot ask for it: `getSettings` returns `hasToken`, a boolean.
   *
   * Starlink calls are the deliberate exception and stay here — they are
   * SAME-ORIGIN requests carrying the page's own session. Issued from the
   * worker they become cross-origin requests from an extension origin, which
   * changes cookie attachment and would turn a working call into a new failure
   * mode for the sake of architectural symmetry.
   */
  const ops = async (type, payload) => {
    try {
      const res = await chrome.runtime.sendMessage(Object.assign({ type: type }, payload || {}));
      return res || { ok: false, error: "no_response", message: "لا استجابة من الإضافة" };
    } catch (e) {
      // A dormant MV3 worker, a reloaded extension, a closing tab. Never the
      // raw error: a wrapped one can carry the request URL.
      console.error("[Ops] bridge", type, e);
      return { ok: false, error: "bridge_unavailable", message: "تعذّر الاتصال بالإضافة — أعد تحميل الصفحة" };
    }
  };

  // Inject the page-context fetch interceptor. It lives in the page's
  // own world (NOT this isolated content-script world) so it can see
  // Starlink's own window.fetch calls — specifically the sign-in POST,
  // on whose 200 OK it jumps to /account/home and skips Starlink's
  // slow OAuth round-trip. Runs on every matched page (cheap; only
  // intercepts the specific sign-in URL).
  try {
    const s = document.createElement("script");
    s.src = chrome.runtime.getURL("inject.js");
    s.async = false;
    s.onload = () => s.remove();
    (document.head || document.documentElement).appendChild(s);
  } catch (e) {
    console.error("[Ops Report] failed to inject sign-in interceptor", e);
  }

  // If Starlink lands on the site root immediately after a successful
  // sign-in, finish the intended account redirect. inject.js sets this
  // marker before navigating away from /auth/login.
  const REDIRECT_UNTIL_KEY = "__slrcAccountHomeRedirectUntil";
  const ALLOWED_PATH = "/account/home";
  const redirectPendingToAccountHome = () => {
    if (location.pathname === ALLOWED_PATH || location.pathname === ALLOWED_PATH + "/") {
      try { sessionStorage.removeItem(REDIRECT_UNTIL_KEY); } catch {}
      return;
    }
    let until = 0;
    try {
      until = Number(sessionStorage.getItem(REDIRECT_UNTIL_KEY) || 0);
    } catch {
      return;
    }
    if (!until) return;
    if (Date.now() > until) {
      try { sessionStorage.removeItem(REDIRECT_UNTIL_KEY); } catch {}
      return;
    }
    if (location.pathname === "/" || location.pathname === "") {
      location.replace(new URL(ALLOWED_PATH, location.origin).href);
    }
  };

  redirectPendingToAccountHome();

  // Mount only on /account/home (SPA-aware).
  const onAllowedRoute = () =>
    location.pathname === ALLOWED_PATH ||
    location.pathname === ALLOWED_PATH + "/";
  const onHomeRoute = () =>
    location.pathname === "/" ||
    location.pathname === "";

  // ---------- UI ----------
  const menuBtn = document.createElement("button");
  menuBtn.id = "slrc-menu-btn";
  menuBtn.type = "button";
  menuBtn.textContent = "☰";
  menuBtn.title = "تقرير العمليات";

  // Logout button — separate from the hamburger menu, sits above it.
  // Use an inline SVG power icon instead of the Unicode glyph (U+23FB)
  // because that codepoint isn't covered by every system font and was
  // falling back to a tofu rectangle on some user machines.
  const logoutBtn = document.createElement("button");
  logoutBtn.id = "slrc-logout-btn";
  logoutBtn.type = "button";
  logoutBtn.title = EXT_STRINGS.act_logout;
  logoutBtn.setAttribute("aria-label", EXT_STRINGS.act_logout);
  // Build the SVG via DOM (no innerHTML) so it stays inside the
  // platform's "no untrusted innerHTML" rule even though this string
  // is hard-coded.
  {
    const NS = "http://www.w3.org/2000/svg";
    const svg = document.createElementNS(NS, "svg");
    svg.setAttribute("viewBox", "0 0 24 24");
    svg.setAttribute("width", "20");
    svg.setAttribute("height", "20");
    svg.setAttribute("fill", "none");
    svg.setAttribute("stroke", "currentColor");
    svg.setAttribute("stroke-width", "2");
    svg.setAttribute("stroke-linecap", "round");
    svg.setAttribute("stroke-linejoin", "round");
    svg.setAttribute("aria-hidden", "true");
    // Vertical stroke (top of the power glyph)
    const line = document.createElementNS(NS, "line");
    line.setAttribute("x1", "12"); line.setAttribute("y1", "3");
    line.setAttribute("x2", "12"); line.setAttribute("y2", "12");
    // Open arc around it
    const path = document.createElementNS(NS, "path");
    path.setAttribute("d", "M5.5 8.5a8 8 0 1 0 13 0");
    svg.appendChild(line);
    svg.appendChild(path);
    logoutBtn.appendChild(svg);
  }

  const homeLoginBtn = document.createElement("button");
  homeLoginBtn.id = "slrc-home-login-btn";
  homeLoginBtn.type = "button";
  homeLoginBtn.textContent = "تسجيل الدخول";

  const menu = document.createElement("div");
  menu.id = "slrc-menu";

  const btn = document.createElement("button");
  btn.id = "slrc-btn";
  btn.className = "slrc-menu-item";
  btn.type = "button";
  btn.textContent = EXT_STRINGS.act_copy_report;

  const addBtn = document.createElement("button");
  addBtn.id = "slrc-add-btn";
  addBtn.className = "slrc-menu-item";
  addBtn.type = "button";
  addBtn.textContent = EXT_STRINGS.act_billing_contact;

  const dsBtn = document.createElement("button");
  dsBtn.id = "slrc-ds-btn";
  dsBtn.className = "slrc-menu-item";
  dsBtn.type = "button";
  dsBtn.textContent = EXT_STRINGS.act_data_sharing;

  const pauseBtn = document.createElement("button");
  pauseBtn.id = "slrc-pause-btn";
  pauseBtn.className = "slrc-menu-item";
  pauseBtn.type = "button";
  pauseBtn.textContent = EXT_STRINGS.act_pause;

  // Reactivates a line whose subscription ENDED, on the plan it already has,
  // or one the employee put into Standby: OPS_REACTIVATION refuses every
  // other state before a request is built.
  const reactivateBtn = document.createElement("button");
  reactivateBtn.id = "slrc-reactivate-btn";
  reactivateBtn.className = "slrc-menu-item";
  reactivateBtn.type = "button";
  reactivateBtn.textContent = EXT_STRINGS.ops_reactivate_button;

  const allBtn = document.createElement("button");
  allBtn.id = "slrc-all-btn";
  allBtn.className = "slrc-menu-item";
  allBtn.type = "button";
  allBtn.textContent = EXT_STRINGS.act_execute_all;

  const accBtn = document.createElement("button");
  accBtn.id = "slrc-acc-btn";
  accBtn.className = "slrc-menu-item";
  accBtn.type = "button";
  accBtn.textContent = EXT_STRINGS.act_export_accounts;

  // Reads Starlink and syncs LEVANT, and nothing else — the safe retry when
  // the provider operations already landed and only LEVANT did not.
  const syncBtn = document.createElement("button");
  syncBtn.id = "slrc-sync-btn";
  syncBtn.className = "slrc-menu-item";
  syncBtn.type = "button";
  syncBtn.textContent = EXT_STRINGS.ops_sync_button;

  menu.appendChild(allBtn);
  menu.appendChild(syncBtn);
  menu.appendChild(pauseBtn);
  menu.appendChild(reactivateBtn);
  menu.appendChild(dsBtn);
  menu.appendChild(addBtn);
  menu.appendChild(btn);
  menu.appendChild(accBtn);

  /*
   * One registry for every surface (ops/action-registry.js).
   *
   * A menu item, a keyboard shortcut and the LEVANT panel all reach an
   * operation through `actions.invoke(id)` — never by calling it directly and
   * never by pressing a button for one another — so the busy lock, the
   * one-account-write-at-a-time rule and the execution-time availability check
   * stand in front of all three. The implementations are registered at the end
   * of this file, against ids in ops/action-catalog.js.
   */
  const actions = OPS_ACTION_REGISTRY.shared({
    catalog: OPS_ACTION_CATALOG,
    // An extension reloaded under this tab leaves this script orphaned: it can
    // no longer reach the worker, so nothing may start half an operation.
    contextAlive: () => {
      try {
        return Boolean(chrome.runtime && chrome.runtime.id);
      } catch {
        return false;
      }
    },
    onError: (e) => console.error("[Ops] action", e),
  });

  const MENU_ACTIONS = [
    [allBtn, "ops.executeAll"],
    [syncBtn, "ops.syncLevant"],
    [pauseBtn, "ops.pause"],
    [reactivateBtn, "ops.reactivate"],
    [dsBtn, "ops.dataSharing"],
    [addBtn, "ops.billingContact"],
    [btn, "ops.copyReport"],
    [accBtn, "ops.exportAccounts"],
  ];
  for (const [el, id] of MENU_ACTIONS) {
    el.dataset.action = id;
    el.title = EXT_STRINGS[OPS_ACTION_CATALOG.get(id).descriptionKey] || "";
  }

  const toast = document.createElement("div");
  toast.id = "slrc-toast";

  const mount = () => {
    if (!document.body) return;
    if (!document.getElementById("slrc-menu-btn")) document.body.appendChild(menuBtn);
    if (!document.getElementById("slrc-logout-btn")) document.body.appendChild(logoutBtn);
    if (!document.getElementById("slrc-menu")) document.body.appendChild(menu);
    if (!document.getElementById("slrc-toast")) document.body.appendChild(toast);
  };

  const unmount = () => {
    menu.classList.remove("slrc-show");
    menuBtn.classList.remove("slrc-open");
    menuBtn.textContent = "☰";
    logoutBtn.classList.remove("slrc-hidden");
    for (const el of [menuBtn, logoutBtn, menu, toast]) {
      if (el && el.parentNode) el.parentNode.removeChild(el);
    }
  };

  const mountHomeLogin = () => {
    if (!document.body) return;
    if (!document.getElementById("slrc-home-login-btn")) document.body.appendChild(homeLoginBtn);
  };

  const unmountHomeLogin = () => {
    if (homeLoginBtn && homeLoginBtn.parentNode) homeLoginBtn.parentNode.removeChild(homeLoginBtn);
  };

  // What else follows the page — the LEVANT panel joins at the end of this
  // file. One coordinator: the history wrap, popstate and the href check
  // below are the only route listeners, whoever needs to know.
  const routeWatchers = [];

  const reconcileRoute = () => {
    redirectPendingToAccountHome();
    if (onAllowedRoute()) mount();
    else unmount();
    if (onHomeRoute()) mountHomeLogin();
    else unmountHomeLogin();
    for (const watch of routeWatchers) {
      try { watch(); } catch (e) { console.error("[Ops] route watcher", e); }
    }
  };

  if (document.body) reconcileRoute();
  else document.addEventListener("DOMContentLoaded", reconcileRoute);

  const wrapHistory = (fnName) => {
    const orig = history[fnName];
    if (typeof orig !== "function" || orig.__slrcWrapped) return;
    const wrapped = function () {
      const ret = orig.apply(this, arguments);
      try { reconcileRoute(); } catch {}
      return ret;
    };
    wrapped.__slrcWrapped = true;
    history[fnName] = wrapped;
  };
  wrapHistory("pushState");
  wrapHistory("replaceState");
  window.addEventListener("popstate", reconcileRoute);
  let lastHref = location.href;
  setInterval(() => {
    if (location.href === lastHref) return;
    lastHref = location.href;
    reconcileRoute();
  }, 1000);

  /*
   * The floating hamburger and power button give way to LEVANT. While LEVANT
   * is the screen its «⋯» has export and sign-out, and the two buttons only
   * covered its cards (the owner's phone, 2026-10-03). Minimized on a desktop
   * they come back; on a phone they never show beside LEVANT — the
   * «LEVANT ↑» button is the one control there (ops.css). Bound late: the
   * panel is created at the end of this file.
   */
  let levantShown = () => ({ present: false, expanded: false });
  const followLevant = () => {
    const { present, expanded } = levantShown();
    for (const el of [menuBtn, logoutBtn, menu]) {
      el.classList.toggle("slrc-levant-present", present);
      el.classList.toggle("slrc-levant-expanded", present && expanded);
    }
    if (present && expanded && menuOpen) setMenuOpen(false);
  };

  // Menu open/close.
  let menuOpen = false;
  const setMenuOpen = (open) => {
    menuOpen = open;
    menu.classList.toggle("slrc-show", open);
    menuBtn.classList.toggle("slrc-open", open);
    menuBtn.textContent = open ? "✕" : "☰";
    // Hide logout while the menu is open to avoid visual collision
    // (menu items stack from bottom:92px upward, exactly where the
    // logout button sits).
    logoutBtn.classList.toggle("slrc-hidden", open);
  };
  menuBtn.addEventListener("click", () => setMenuOpen(!menuOpen));
  document.addEventListener("click", (e) => {
    if (!menuOpen) return;
    if (menu.contains(e.target) || menuBtn.contains(e.target)) return;
    setMenuOpen(false);
  });

  homeLoginBtn.addEventListener("click", () => {
    window.location.href = new URL(ALLOWED_PATH, location.origin).href;
  });

  // ---------- Logout ----------
  // No confirmation popup — the action is reversible (just log back in)
  // and a popup adds friction every single time. One click = done.
  //
  // Bounded: 0.13.0 waited on this DELETE with no limit, and while Starlink
  // did not answer the sign-out never left the account page (Hermes
  // inventory 258 and 260, 2026-10-26). Whatever the DELETE did, /account/home
  // then shows whether the session ended: that page, never this request and
  // never the navigation itself, is what a caller checks — a session that did
  // not end opens the account again.
  const SIGN_OUT_TIMEOUT_MS = 8000;
  const runLogoutAction = async () => {
    logoutBtn.disabled = true;
    logoutBtn.style.opacity = "0.6";
    logoutBtn.style.cursor = "wait";
    try {
      await fetch("/api/auth/v1/session", {
        method: "DELETE",
        credentials: "include",
        headers: { Accept: "application/json" },
        signal: AbortSignal.timeout(SIGN_OUT_TIMEOUT_MS),
      });
    } catch (e) {
      // Even if the DELETE fails or does not answer in time (network, etc.)
      // we still redirect to login so the user isn't stuck.
      console.error("[Ops Report] logout DELETE failed", e);
    }
    // Do not hard-code Starlink's long /auth/login?ReturnUrl=... URL.
    // It contains per-flow OAuth values (state, nonce, code_challenge).
    // Hitting /account/home lets Starlink generate a fresh login URL
    // whose return target is the account page.
    window.location.href = "/account/home";
  };

  const setBtnState = (el, state, text) => {
    el.classList.remove("slrc-loading", "slrc-success", "slrc-error");
    if (state) el.classList.add(`slrc-${state}`);
    el.textContent = text;
  };

  /*
   * Success flashes; a FAILURE stays until it is dismissed.
   *
   * Both used to disappear after 2200ms. An operations failure is a sentence
   * an operator has to read, often in Arabic, sometimes naming an identifier —
   * and it was gone before they had looked up from the page they had just
   * clicked on. That is how "it just doesn't work" reaches a maintainer with no
   * message attached, which is most of why the last two incidents took as long
   * as they did.
   *
   * Dismissal is a click anywhere on the toast, plus Escape. No auto-timer at
   * all on the error path: a longer timeout is the same bug with a bigger
   * number in it.
   */
  let toastTimer = null;
  const hideToast = () => {
    toast.classList.remove("slrc-show");
    toast.classList.remove("slrc-dismissible");
  };
  // `sticky`: a success that carries detail to read — what a sync changed —
  // stays until dismissed too, for the same reason a failure does.
  const showToast = (msg, ok = true, sticky = false) => {
    if (toastTimer) { clearTimeout(toastTimer); toastTimer = null; }
    toast.textContent = msg;
    toast.style.background = ok ? "rgba(26,127,55,0.95)" : "rgba(179,36,36,0.95)";
    toast.classList.add("slrc-show");
    toast.classList.toggle("slrc-dismissible", !ok || sticky);
    if (ok && !sticky) {
      toastTimer = setTimeout(hideToast, 2200);
    }
  };
  toast.addEventListener("click", hideToast);
  document.addEventListener("keydown", (e) => {
    if (e.key === "Escape") hideToast();
  });

  // ---------- ID extraction ----------

  /*
   * The service-line document, from the one endpoint that describes it.
   *
   * Both the identity path and the report read this document; keeping the URL
   * in one place is what stops them drifting onto different endpoints and
   * describing different hardware. Callers handle their own failures — a
   * report degrades, identity refuses.
   */
  const fetchServiceLine = (sl) =>
    apiGet(`/api/webagg/v2/accounts/service-line/${encodeURIComponent(sl)}`);
  /*
   * Which line LEVANT is about on this page is decided by the workspace
   * (`OPS_WORKSPACE`, wired below): it reads the account's own line list —
   * the read Starlink's Home makes — and holds the answer for this page, with
   * the employee's pick when the account has several lines. Bound late
   * because the workspace draws on the LEVANT screen, created at the end.
   */
  let workspace = null;

  /** The context read for THIS page, if there is one. */
  const currentLineContext = () => (workspace ? workspace.currentLineContext() : null);

  /** The line, read now when this page has no settled answer yet. */
  const ensureServiceLine = async () => (workspace ? workspace.ensureServiceLine() : null);

  /**
   * The service line THIS PAGE is about.
   *
   * The address bar first — the provider's own page for a line. Otherwise the
   * line this page's SETTLED context decided, and nothing when it decided
   * nothing (several lines and no pick, none, unreadable) or Starlink's
   * session is still coming up. Never the rendered page,
   * localStorage, sessionStorage or cookies: those survive navigation or
   * render late, and the service line decides which physical device every
   * LEVANT-facing operation acts on.
   */
  const findServiceLineId = () => {
    const fromUrl = OPS_DEVICE_IDENTITY.serviceLineFromUrl(location.href);
    if (fromUrl) return fromUrl;
    const context = currentLineContext();
    return context && context.settled ? context.serviceLineId : null;
  };

  /**
   * What the provider says the terminal on this service line IS.
   *
   * The identity every LEVANT-facing operation now sends. Not the provider's
   * `accountReferenceId`: a device can be transferred, and its ACC changes when
   * it is while the dish, KIT and terminal id do not — so ACC identified an
   * account only until the device actually moved, and the failure reached the
   * operator as "no matching account".
   *
   * Evidence only. The server resolves it inside the caller's own scope, in
   * the order serial, KIT, UT, and refuses a contradiction.
   *
   * Throws with a machine-readable `reason`, like `fetchAccountContext`.
   */
  const fetchDeviceIdentity = async () => {
    const sl = findServiceLineId();
    if (!sl) {
      const err = new Error(EXT_STRINGS.ops_service_line_missing);
      err.reason = 'starlink_service_line_missing';
      throw err;
    }

    let payload = null;
    try {
      payload = await fetchServiceLine(sl);
    } catch {
      const err = new Error(EXT_STRINGS.ops_service_line_unreadable);
      err.reason = OPS_DEVICE_IDENTITY.REASON_UNREADABLE;
      throw err;
    }

    const identity = OPS_DEVICE_IDENTITY.deviceIdentity(payload);
    if (identity.ok) return identity;

    const message =
      identity.reason === OPS_DEVICE_IDENTITY.REASON_TERMINALS_MISSING
        ? EXT_STRINGS.ops_terminals_missing
        : identity.reason === OPS_DEVICE_IDENTITY.REASON_TERMINALS_AMBIGUOUS
          ? EXT_STRINGS.ops_terminals_ambiguous
          : identity.reason === OPS_DEVICE_IDENTITY.REASON_IDENTIFIERS_MISSING
            ? EXT_STRINGS.ops_device_unidentified
            : EXT_STRINGS.ops_service_line_unreadable;

    const err = new Error(message);
    err.reason = identity.reason;
    throw err;
  };

  /*
   * PROVIDER account context — never LEVANT identity.
   *
   * Answers "which row of Starlink's account list is the account on screen",
   * which is where the billing day and the report's account fields come from.
   * Which LEVANT account a device belongs to is a different question, answered
   * by `fetchDeviceIdentity`.
   *
   * The page size beside the `accountNumber` filter is deliberate: nothing
   * proves Starlink honours the filter, so the request has to work either way —
   * honoured, one row; ignored, a collection the parser finds the pinned row
   * in. Absent from the collection is `null`, never row zero.
   */
  const fetchAccountNumberFromApi = async () => {
    const pinned = OPS_ACCOUNT_CONTEXT.accountNumberFromUrl(location.href);
    const query = pinned
      ? `?accountNumber=${encodeURIComponent(pinned)}&limit=100`
      : "?limit=2";

    let payload = null;
    try {
      payload = await apiGet("/api/accounts/v2/accounts" + query);
    } catch {
      return null;
    }

    const found = OPS_ACCOUNT_CONTEXT.accountNumberOnly(payload, pinned);
    return found.ok ? found.accountNumber : null;
  };

  /*
   * The provider account this page is about: the address bar, then the
   * authenticated session, and nothing else.
   *
   * Never browser storage or cookies — those survive navigation, so a value
   * from them names whatever was last looked at. Used by the report body and
   * the data-sharing preference, both of which act on STARLINK. `null` is a
   * refusal, not a prompt to look harder.
   */
  const pinnedProviderAccountNumber = async () => {
    const fromUrl = OPS_ACCOUNT_CONTEXT.accountNumberFromUrl(location.href);
    if (fromUrl) return fromUrl;

    return await fetchAccountNumberFromApi();
  };

  // ---------- Fetch helper ----------
  /*
   * Every READ of Starlink ends. 0.13.0 awaited them with no bound: a request
   * a freshly signed-in session never answered held LEVANT's first read —
   * every account action disabled, «Starlink still loading» — and kept the
   * inventory report from starting, until the socket gave up minutes later
   * (Hermes inventory 258 and 260, 2026-10-26), while a fresh request was
   * answered at once. A read that runs out rejects like a dropped connection:
   * the workspace reads again on its own schedule, and the report records the
   * source as unreadable. Writes keep no bound: an abandoned write is an
   * unknown outcome, never a failure.
   */
  const STARLINK_READ_TIMEOUT_MS = 10000;
  const starlinkReadSignal = () => AbortSignal.timeout(STARLINK_READ_TIMEOUT_MS);
  const apiGet = async (url) => {
    const res = await fetch(url, {
      method: "GET",
      credentials: "include",
      headers: { Accept: "application/json" },
      signal: starlinkReadSignal(),
    });
    if (!res.ok) throw new Error(`HTTP ${res.status}`);
    return res.json();
  };
  // The same bounded read, never answered from the browser's HTTP cache: the
  // billing flow decides writes on it, so it must be what Starlink holds now.
  const apiGetFresh = async (url) => {
    const res = await fetch(url, {
      method: "GET",
      credentials: "include",
      cache: "no-store",
      headers: { Accept: "application/json" },
      signal: starlinkReadSignal(),
    });
    if (!res.ok) throw new Error(`HTTP ${res.status}`);
    return res.json();
  };

  /*
   * The ONE other non-GET read this content script makes, alongside the
   * telemetry-cache query below — and like it, a fixed door: the URL is fixed
   * here and the body is built here, a page of tickets and nothing else.
   *
   * Starlink lists a customer's support tickets with a POST query (observed on
   * the live site via its own Support page); there is no GET for the list. It
   * is a READ — a query that returns rows and changes nothing. The ticket
   * read/unread marker is a SEPARATE PUT the real page sends on its own and
   * this extension never does: «تقرير الجرد» reads a ticket without marking
   * it read. No ticket is created, answered, reopened or
   * closed here. `searchText`/`statuses` are fixed empty so the query is
   * every ticket, newest decided by the report from `createdDate`/
   * `lastCommentDate`, not by a server-side filter nobody proved.
   */
  const TICKETS_QUERY_URL = "/api/webagg/v2/tickets/query";
  const queryTickets = async (pageIndex, limit) => {
    const res = await fetch(TICKETS_QUERY_URL, {
      method: "POST",
      credentials: "include",
      headers: { "Content-Type": "application/json", Accept: "application/json" },
      signal: starlinkReadSignal(),
      body: JSON.stringify({
        pageIndex: Number.isInteger(pageIndex) && pageIndex >= 0 ? pageIndex : 0,
        limit: Number.isInteger(limit) && limit > 0 ? limit : 25,
        searchText: "",
        statuses: [],
      }),
    });
    if (!res.ok) throw new Error(`HTTP ${res.status}`);
    return res.json();
  };

  /* One ticket's detail — a GET, read-only, used only for a recent ticket's
   * latest-comment excerpt. Reading it does not change its read state. */
  const getTicketExternal = (reference) =>
    apiGet(`/api/support/v2/tickets/${encodeURIComponent(reference)}/external`);

  /* The line's roam/travel restriction — a GET; `content` null means none. */
  const getRoamRestriction = (sl) =>
    apiGet(`/api/accounts/v1/public/roam-restriction/${encodeURIComponent(sl)}`);

  // ---------- «سجل عمليات Starlink» ----------
  /*
   * Every Starlink write this menu makes — and every one the employee makes
   * with Starlink's own buttons, seen by inject.js — is recorded in LEVANT,
   * success and failure alike.
   *
   * Recording never blocks, delays or undoes an operation: it runs after
   * Starlink answered, and a failure to record is a console line. The event
   * carries identifiers the page read — the logins, the device, the service
   * line, the ACC — and the server decides which LEVANT account that is and
   * records the token's person as the one who did it.
   */
  const operationContext = async (serviceLineId) => {
    const context = { aliasEvidence: [], device: null, serviceLineId: serviceLineId || null, accountReference: null };
    try {
      context.aliasEvidence = (await OPS_PROVIDER_SNAPSHOT.collectAliasEvidence(apiGet)).evidence;
    } catch {}
    try {
      const sl = serviceLineId || findServiceLineId();
      context.serviceLineId = sl || null;
      if (sl) {
        const identity = OPS_DEVICE_IDENTITY.deviceIdentity(await fetchServiceLine(sl));
        if (identity.ok) {
          context.device = identity;
          context.accountReference = identity.accountReferenceId;
        }
      }
    } catch {}
    if (!context.accountReference) {
      try { context.accountReference = OPS_ACCOUNT_CONTEXT.accountNumberFromUrl(location.href); } catch {}
    }
    return context;
  };

  /*
   * Hand one event to the worker, which keeps it in a durable outbox and
   * delivers it to LEVANT now or later (event-outbox.js). The id is chosen
   * HERE, once, before the first attempt: a handoff the worker never answered
   * — a worker restarting between two messages — is repeated with the same
   * id, the same operation time and the same facts, which the outbox and
   * LEVANT both treat as the same event. An orphaned page (the extension reloaded) cannot reach the
   * worker at all and stops trying.
   */
  const HANDOFF_RETRY_MS = [500, 1500];

  const reportOperation = async (event, knownContext) => {
    // WHEN it happened: the caller's stamp, taken the moment Starlink
    // answered (a human decision: when it was made; the page observer: as
    // its message arrived). Every caller passes one — a package test holds
    // them to it — and `now` is only a last resort, still taken before the
    // context reads below, which take seconds. Chosen once with the id; the
    // outbox re-sends exactly this, so an event delivered hours late is still
    // filed at the hour it was done.
    const occurredAt = event.occurredAt || new Date().toISOString();
    try {
      const context = knownContext || (await operationContext(event.serviceLineId));
      const message = {
        event: {
          eventId: event.eventId || crypto.randomUUID(),
          occurredAt: occurredAt,
          correlationId: event.correlationId || null,
          operation: event.operation,
          source: event.source || OPS_OPERATION_EVENTS.SOURCE_EXTENSION,
          result: event.result,
          aliasEvidence: context.aliasEvidence,
          device: context.device,
          serviceLineId: context.serviceLineId,
          accountReference: context.accountReference,
          productId: event.productId || null,
          previousValue: OPS_OPERATION_EVENTS.displayValue(event.previousValue),
          newValue: OPS_OPERATION_EVENTS.displayValue(event.newValue),
          errorCode: event.errorCode || null,
          details: event.details || null,
        },
      };
      let res = await ops("opsReportEvent", message);
      for (const wait of HANDOFF_RETRY_MS) {
        if (!res || res.error !== "bridge_unavailable" || !(chrome.runtime && chrome.runtime.id)) break;
        await new Promise((r) => setTimeout(r, wait));
        res = await ops("opsReportEvent", message);
      }
      if (!res || !res.ok) console.warn("[Ops] operation not recorded", event.operation, res && res.error);
      return res;
    } catch (e) {
      console.warn("[Ops] operation not recorded", event.operation, e && e.name);
      return null;
    }
  };

  // ---------- Date helper ----------
  const fmtShortDate = (iso) => {
    if (!iso) return "";
    const d = new Date(iso);
    if (isNaN(d)) return String(iso);
    return `${d.getDate()}/${d.getMonth() + 1}/${d.getFullYear()}`;
  };

  // ---------- Quick-report style section builders ----------
  // Returns { name, email }. The name's primary source is the account
  // contact endpoint (accountName is the account's registered name, not
  // the signed-in user's). Email still comes from /auth/auth/user because
  // KUNYA is derived from the login email, and the old name sources stay
  // as fallbacks in case the contact call fails.
  const buildAccountInfo = async (acc) => {
    let name = "";
    let email = "";

    // Primary name source: accounts/v3 contact. Its `content` is an ARRAY
    // of account rows — reading `content.accountName` directly misses and
    // silently hands the name back to the fallback API. Prefer the row for
    // the current account number; otherwise take the first row.
    try {
      const j = await apiGet("/api/accounts/v3/accounts/contact");
      const rows = j && Array.isArray(j.content) ? j.content
        : j && j.content ? [j.content]
        : [];
      const row = rows.find((r) => r && acc && r.accountNumber === acc) || rows[0];
      if (row && row.accountName) name = row.accountName;
    } catch {
      /* fall through to auth/user */
    }

    // Email (for KUNYA) + fallback name source.
    try {
      const j = await apiGet("/api/auth/auth/user");
      // Fields are at the top level (not under content).
      const top = j && (j.content || j);
      if (top) {
        if (!name) {
          name = top.name || top.accountName ||
            [top.givenName, top.familyName].filter(Boolean).join(" ") || "";
        }
        email = top.email || "";
      }
    } catch {
      /* fall through to v2 */
    }

    // Fallback: v2 accounts lookup — only if we still don't have a name.
    if (!name && acc) {
      try {
        const j = await apiGet(`/api/accounts/v2/accounts?accountNumber=${encodeURIComponent(acc)}`);
        const c = j && j.content;
        if (c) {
          if (c.accountName || c.name) {
            name = c.accountName || c.name;
          } else if (Array.isArray(c.results) && c.results[0]) {
            name = c.results[0].accountName || c.results[0].name || "";
          }
        }
      } catch {}
    }

    return { name, email };
  };

  // Returns raw device + subscription fields. No formatting here —
  // buildReport assembles the final KEY:value lines.
  const buildServiceLineData = async (sl, rawLine = null) => {
    try {
      const j = rawLine || await fetchServiceLine(sl);
      /*
       * The SAME terminal selection the identity path uses, not `[0]`.
       *
       * Row zero is the installed device only when the line has one terminal.
       * On a line whose terminal was replaced it names hardware that is gone —
       * and this function feeds the report an operator reads and forwards, so
       * the report would describe a different device from the one the same run
       * just billed. One selector, one answer.
       */
      const selected = OPS_DEVICE_IDENTITY.selectTerminal(j);
      const ut = selected.terminal || null;
      const sub = (j && j.content && j.content.subscription) || {};
      return {
        userTerminalId: (ut && ut.userTerminalId) || "",
        serialNumber: (ut && ut.serialNumber) || "",       // KIT...
        dishSerialNumber: (ut && ut.dishSerialNumber) || "", // M1HT...
        productDescription: sub.productDescription || "",
        productId: sub.productId || "",
        active: sub.active,
        isSuspended: sub.isSuspended,
        isPaused: sub.isPaused,
      };
    } catch {
      return {
        userTerminalId: "",
        serialNumber: "",
        dishSerialNumber: "",
        productDescription: "",
        productId: "",
      };
    }
  };

  const formatMoney = (amount, currency) => {
    if (amount === null || amount === undefined || currency === null || currency === undefined) return "";
    const n = Number(amount);
    if (!Number.isFinite(n)) return "";
    const clean = Number.isInteger(n) ? String(n) : n.toFixed(2).replace(/0+$/, "").replace(/\.$/, "");
    return `${clean} ${currency}`.trim();
  };

  const fetchPaymentDueNote = async () => {
    const byCurrency = new Map();
    const add = (amount, currency) => {
      const n = Number(amount);
      if (!Number.isFinite(n) || n <= 0 || !currency) return;
      const key = String(currency);
      byCurrency.set(key, (byCurrency.get(key) || 0) + n);
    };

    // Amount currently payable on the account/device. This is intentionally
    // separate from FINANCIAL_STATUS, which is the recurring subscription price.
    try {
      const j = await apiGet("/api/webagg/v1/public/billing/payable-balances");
      const balances = (j && j.content && Array.isArray(j.content.balances) && j.content.balances) || [];
      for (const b of balances) add(b && b.dueAmount, b && b.isoCurrencyCode);
    } catch {}

    // Fallback if payable-balances is unavailable.
    if (!byCurrency.size) {
      try {
        const j = await apiGet("/api/billing/v1/public/balance/order-or-invoice?pageIndex=0&limit=10&excludeFullyInvoicedOrders=true&sortOrder=2&orderVersion=1");
        const results = (j && j.content && Array.isArray(j.content.results) && j.content.results) || [];
        for (const r of results) add(r && r.outstandingBalance, r && r.isoCurrencyCode);
      } catch {}
    }

    if (!byCurrency.size) return "";
    return Array.from(byCurrency.entries())
      .map(([currency, amount]) => formatMoney(amount, currency))
      .filter(Boolean)
      .join(", ");
  };

  const fetchBillingDueDate = async () => {
    try {
      const j = await apiGet("/api/webagg/v1/public/subscriptions/query?limit=1");
      let day = null;
      if (j && j.content && Array.isArray(j.content.results) && j.content.results[0]) {
        day = j.content.results[0].billingDayOfMonth;
      } else if (j && j.content) {
        day = j.content.billingDayOfMonth;
      }
      // The whole rule lives in OPS_REPORT_VALUES so it can be executed by a
      // test. This used to roll a billing day that had already passed into
      // NEXT month, which is the next OCCURRENCE of the day and not what the
      // field means.
      return OPS_REPORT_VALUES.currentMonthDueDate(day, new Date());
    } catch {
      return "";
    }
  };

  const fetchBillingContactRaw = async () => {
    try {
      const j = await apiGet("/api/webagg/v3/accounts/contacts?page=0&limit=10");
      const list =
        (j && j.content && Array.isArray(j.content.results) && j.content.results) || [];
      const billing = list.find((c) => Array.isArray(c.roles) && c.roles.includes(1004));
      if (billing && billing.email) {
        const at = billing.email.indexOf("@");
        const local = at > 0 ? billing.email.slice(0, at) : billing.email;
        return local.replace(/-/g, ".");
      }
      return "";
    } catch {
      return "";
    }
  };

  // ---------- Build report (quick-report style) ----------
  const buildReport = async () => {
    // The account the operator is ON, never one storage remembers: the report
    // is sent to LEVANT naming this account, and LEVANT authorizes it.
    const reportHref = location.href;
    const acc = await pinnedProviderAccountNumber();
    const sl = findServiceLineId();
    const current = () => location.href === reportHref && findServiceLineId() === sl;
    if (!acc) throw new Error("لم يتم العثور على رقم الحساب");
    if (!sl) throw new Error("لم يتم العثور على Service Line — افتح صفحة الاشتراك أولاً");
    const rawLine = await fetchServiceLine(sl);
    if (!current()) throw new Error("تغيّر الحساب أثناء إعداد التقرير — أعد المحاولة.");

    // The report's device, subscription and reviewed plan share ONE line read.
    const [accInfo, slData, dueDate, billingContact, paymentDueNote, snapshot] = await Promise.all([
      buildAccountInfo(acc),
      buildServiceLineData(sl, rawLine),
      fetchBillingDueDate(),
      fetchBillingContactRaw(),
      fetchPaymentDueNote(),
      OPS_PROVIDER_SNAPSHOT.collect({ get: apiGet, getServiceLine: async (id) => {
        if (id !== sl) throw new Error("report_line_changed");
        return rawLine;
      }, href: reportHref, serviceLineId: sl, operationId: crypto.randomUUID(),
      extensionVersion: chrome.runtime.getManifest().version, observedAt: new Date().toISOString() }),
    ]);
    if (!current() || snapshot.service_line?.account_reference_id !== acc
      || snapshot.account?.provider_account_reference !== acc) {
      throw new Error("تغيّر الحساب أثناء إعداد التقرير — أعد المحاولة.");
    }
    const accName = accInfo.name;
    const accEmail = accInfo.email;

    // ── Derived values per the approved schema ──
    //
    // DUE_DATE is the account's billing day in the month being reported, and
    // nothing else. The invoice's own periodEndDate used to win here, which
    // meant the field usually showed a date from a different fact and often a
    // different month — and it hid the rollover defect in fetchBillingDueDate
    // by rarely letting it through. One date, one source; an account with no
    // billing day now drops the line rather than substituting another date.

    // STATUS: plain Arabic, no emoji.
    let statusText = "";
    if (slData.isSuspended === true) statusText = "موقوف";
    else if (slData.isPaused === true) statusText = "إيقاف مؤقت";
    else if (slData.active === true) statusText = "فعال";
    else if (slData.active === false) statusText = "غير فعال";

    // PLAN_TYPE is the reviewed provider name, not the stored LEVANT plan.
    // Unknown/restricted evidence omits it; no SKU or price is invented.
    const planLabel = await OPS_REPORT_VALUES.reviewedPlanName({ snapshot, serviceLineId: sl,
      requestContext: (body) => ops("opsAccountContext", body), isCurrent: current });
    if (!current()) throw new Error("تغيّر الحساب أثناء إعداد التقرير — أعد المحاولة.");

    // FINANCIAL_STATUS: what LEVANT charges for this plan, decided by the
    // plan's IDENTITY.
    //
    // It used to be the plan name joined to whatever recurring amount could be
    // scraped off the provider — so "Roam Unlimited - 45 EUR" reported 45, a
    // Starlink figure, in a field the office reads as ours. Roam Unlimited is
    // 130 and Roam 100GB is 65 whatever the provider is charging this month.
    //
    // An unrecognised plan returns null and the assembly below drops the line.
    const financialStatus = OPS_REPORT_VALUES.financialStatusFor(slData);

    // DEVICE_UT: prepend "ut" to the userTerminalId per schema.
    const utValue = slData.userTerminalId ? `ut${slData.userTerminalId}` : "";

    // KUNYA: strip @domain and dashes → dots (camouflaged).
    let kunyaValue = "";
    if (accEmail) {
      const at = accEmail.indexOf("@");
      const local = at > 0 ? accEmail.slice(0, at) : accEmail;
      kunyaValue = local.replace(/-/g, ".");
    }

    // ── Assemble. Empty values drop the whole line. ──
    const fields = [
      ["ACCOUNT_ID",   acc],
      ["ACCOUNT_NAME", accName],
      ["DEVICE_KIT",   slData.serialNumber],
      ["DEVICE_SN",    slData.dishSerialNumber],
      ["DEVICE_UT",    utValue],
      ["PLAN_TYPE",    planLabel],
      ["FINANCIAL_STATUS", financialStatus],
      ["STATUS",       statusText],
      ["DUE_DATE",     dueDate],
      ["NOTES",        paymentDueNote],
      ["BILLING",      billingContact],
      ["KUNYA",        kunyaValue],
    ];

    const body = fields
      .filter(([, v]) => v !== null && v !== undefined && v !== "")
      .map(([k, v]) => `${k}: ${v}`)
      .join("\n");

    return `=== START ===\n${body}\n=== END ===`;
  };

  const copyToClipboard = async (text) => {
    try {
      await navigator.clipboard.writeText(text);
    } catch {
      const ta = document.createElement("textarea");
      ta.value = text;
      ta.style.position = "fixed";
      ta.style.opacity = "0";
      document.body.appendChild(ta);
      ta.select();
      document.execCommand("copy");
      document.body.removeChild(ta);
    }
  };

  // ---------- Report ----------
  const runReportAction = async (ctx) => {
    ctx.status("loading", "⏳ جاري التحميل...");
    try {
      const report = await buildReport();
      await copyToClipboard(report);
      ctx.status("success", "✅ تم النسخ");
      showToast("تم نسخ التقرير", true);
    } catch (e) {
      console.error("[Ops Report]", e);
      ctx.status("error", "❌ خطأ");
      showToast(e.message || "خطأ", false);
    }
  };

  // ---------- «تحليل الاستهلاك» ----------
  // Read only, and no new read: the line's usage history is the usage
  // document this page's read already holds (OPS_WORKSPACE.analyzeUsage, one
  // GET at most through that read's reader). The verdict is
  // OPS_USAGE_ANALYSIS's; this copies its report and shows it in «التفاصيل».
  // An answer for an account or a line that is no longer on screen is
  // dropped by the workspace and nothing is copied.
  const USAGE_FAILURE = {
    not_ready: "usage_failed_not_ready",
    no_line: "usage_failed_no_line",
    read_failed: "usage_failed_read_failed",
    stale: "usage_failed_stale",
  };
  const runUsageAnalysisAction = async (ctx) => {
    ctx.status("loading", EXT_STRINGS.usage_status_reading);
    const result = workspace ? await workspace.analyzeUsage() : { ok: false, reason: "not_ready" };
    if (!result.ok) {
      const text = EXT_STRINGS[USAGE_FAILURE[result.reason] || "usage_failed_read_failed"];
      ctx.status("error", "❌");
      notify(text, false);
      return result;
    }
    const drawn = workspace.lastDrawn();
    const levant = drawn && drawn.levant && drawn.levant.account ? drawn.levant.account : null;
    const report = OPS_USAGE_ANALYSIS.report(result.analysis, {
      account: result.account,
      serviceLine: result.serviceLine,
      levantNumber: levant && typeof levant.account_number === "string" ? levant.account_number : null,
      strings: EXT_STRINGS,
    });
    await copyToClipboard(report);
    overlay.openDetail("usage");
    ctx.status("success", EXT_STRINGS.usage_status_copied);
    notify(EXT_STRINGS.usage_toast_copied, true);
    return result;
  };

  // ---------- «تقرير الجرد» (one-click inventory report) ----------
  /*
   * Hermes's contract, and the human one, are the SAME node — a stable,
   * top-level, light-DOM region (`#levant-inventory-result`) so it is never
   * trapped behind the overlay's state. Its `data-levant-inventory-state`
   * carries `running` → `complete` | `partial` | `error`; the full JSON sits
   * in `[data-levant-inventory-json]`; a copy button is for a person.
   *
   * Click «تقرير الجرد» once, read the state attribute until it is not
   * `running`, then read the JSON. The node is read-only output; it drives no
   * write and holds nothing beyond this page.
   */
  const INVENTORY_HOST_ID = "levant-inventory-result";
  // The optional change-options OFFERS discovery (one extra GET per service
  // line) is OFF for fleet inventory by default: the basic report, the data
  // pool and the current/scheduled subscription are collected without it, and
  // an unread change-options never invalidates a report. Turning it on is a
  // deliberate, owner-approved enrichment mode — not a per-run default.
  const INVENTORY_CHANGE_OPTIONS_ENABLED = false;
  const inventoryOutcome = (report) => {
    if (!report || report.account.account_changed) return "error";
    const bad = (s) => s === "error" || s === "unavailable";
    // A truncated/incomplete source already shows here; a per-line read or
    // roam failure and a stale ticket detail pull the outcome to partial too,
    // so a bounded or failed read is never reported as "complete".
    const sourceBad = Object.values(report.sources || {}).some(bad);
    const lineBad = (report.service_lines || []).some((l) => bad(l.read_status) || (l.roam && bad(l.roam.status)));
    const detailBad = (report.tickets && Array.isArray(report.tickets.recent) ? report.tickets.recent : [])
      .some((t) => t.detail && bad(t.detail.status));
    return sourceBad || lineBad || detailBad ? "partial" : "complete";
  };

  const renderInventoryResult = (state, report, account) => {
    let host = document.getElementById(INVENTORY_HOST_ID);
    if (!host) {
      host = document.createElement("div");
      host.id = INVENTORY_HOST_ID;
      host.setAttribute("role", "region");
      host.setAttribute("aria-label", EXT_STRINGS.inventory_result_title);
      host.setAttribute("dir", "rtl");
      host.setAttribute("lang", "ar");
      host.style.cssText = "position:fixed;inset-block-end:16px;inset-inline-start:16px;z-index:2147483646;" +
        "max-width:min(92vw,520px);max-height:60vh;overflow:auto;background:#0f172a;color:#e2e8f0;" +
        "border:1px solid #2dd4bf;border-radius:14px;padding:12px 14px;font:13px/1.5 system-ui,sans-serif;" +
        "box-shadow:0 10px 30px rgba(0,0,0,.4);";
      const head = document.createElement("div");
      head.style.cssText = "display:flex;align-items:center;justify-content:space-between;gap:10px;margin-block-end:8px;";
      const title = document.createElement("strong");
      title.textContent = EXT_STRINGS.inventory_result_title;
      const status = document.createElement("span");
      status.setAttribute("data-levant-inventory-status", "");
      status.setAttribute("role", "status");
      status.setAttribute("aria-live", "polite");
      status.style.cssText = "font-size:12px;opacity:.9;";
      head.append(title, status);
      const copy = document.createElement("button");
      copy.setAttribute("data-levant-inventory-copy", "");
      copy.type = "button";
      copy.textContent = EXT_STRINGS.inventory_copy_json;
      copy.style.cssText = "margin-block-end:8px;cursor:pointer;background:#134e4a;color:#f0fdfa;border:1px solid #2dd4bf;" +
        "border-radius:8px;padding:4px 10px;font:12px system-ui,sans-serif;";
      const pre = document.createElement("pre");
      pre.setAttribute("data-levant-inventory-json", "");
      pre.style.cssText = "margin:0;white-space:pre-wrap;word-break:break-word;background:#0b1220;" +
        "border-radius:8px;padding:8px;max-height:40vh;overflow:auto;";
      copy.addEventListener("click", () => { copyToClipboard(pre.textContent || ""); notify(EXT_STRINGS.inventory_copied, true); });
      host.append(head, copy, pre);
      document.body.appendChild(host);
    }
    const statusText = {
      running: EXT_STRINGS.inventory_status_running,
      complete: EXT_STRINGS.inventory_status_complete,
      partial: EXT_STRINGS.inventory_status_partial,
      stale: EXT_STRINGS.inventory_status_stale,
      error: report && report.account && report.account.account_changed
        ? EXT_STRINGS.inventory_status_account_changed : EXT_STRINGS.inventory_status_error,
    }[state] || state;
    host.setAttribute("data-levant-inventory-state", state);
    host.setAttribute("data-levant-inventory-version", String(OPS_INVENTORY_REPORT.REPORT_VERSION));
    // The account this result is ABOUT — Hermes verifies it matches the account
    // it meant to read, and the route watcher below invalidates the node when
    // the page moves to another account so a stale report cannot be misread.
    const about = account || (report && report.account ? report.account.account_number : null);
    host.setAttribute("data-levant-inventory-account", about || "");
    // The exact page the report was produced on. Any later navigation (account
    // switch, logout, moving off home) changes this, and the route watcher
    // below invalidates the node — a report is only valid for its own page.
    host.setAttribute("data-levant-inventory-href", location.href);
    if (report && report.generated_at) host.setAttribute("data-levant-inventory-generated-at", report.generated_at);
    const statusEl = host.querySelector("[data-levant-inventory-status]");
    if (statusEl) statusEl.textContent = statusText;
    const pre = host.querySelector("[data-levant-inventory-json]");
    if (pre) pre.textContent = report ? JSON.stringify(report, null, 2) : "";
  };

  /*
   * Stale-result safety for Hermes. The result node is top-level and persists;
   * if the page navigates (account switch, logout, moving off the page it was
   * produced on) without a fresh run, the previous report must not be read as
   * this page's. The account is not in the URL here — it is session-resolved —
   * so staleness is keyed on the HREF the report was produced on: any change
   * invalidates. A run in progress owns the node and is left alone. Hermes also
   * verifies `data-levant-inventory-account`, so this is defence in depth.
   */
  routeWatchers.push(() => {
    const host = document.getElementById(INVENTORY_HOST_ID);
    if (!host || host.getAttribute("data-levant-inventory-state") === "running") return;
    const producedOn = host.getAttribute("data-levant-inventory-href") || "";
    if (producedOn && producedOn !== location.href) {
      host.setAttribute("data-levant-inventory-state", "stale");
      const st = host.querySelector("[data-levant-inventory-status]");
      if (st) st.textContent = EXT_STRINGS.inventory_status_stale;
      const pre = host.querySelector("[data-levant-inventory-json]");
      if (pre) pre.textContent = "";
    }
  });

  const runInventoryReportAction = async (ctx) => {
    ctx.status("loading", EXT_STRINGS.inventory_status_running);
    // The page this run belongs to. A navigation while the reads are in flight
    // (even within the same account, which the collector's account check would
    // not catch) must not produce a `complete` report bound to the NEW page —
    // checked after collection, since the route watcher leaves a running node
    // alone on purpose.
    const launchHref = location.href;
    let report;
    let accountBefore = null;
    try {
      accountBefore = await pinnedProviderAccountNumber();
      // Stamp the account on the node from the first moment, so a stale prior
      // report is overwritten and the running node already names this account.
      renderInventoryResult("running", null, accountBefore);
      const logins = Array.from(new Set(
        ((await OPS_PROVIDER_SNAPSHOT.collectAliasEvidence(apiGet)).evidence || [])
          .map((e) => e && typeof e.email === "string" ? e.email : null).filter(Boolean),
      ));
      report = await OPS_INVENTORY_REPORT.collect({
        now: Date.now(),
        extensionVersion: chrome.runtime.getManifest().version,
        accountNumberBefore: accountBefore,
        accountNumberAfter: () => pinnedProviderAccountNumber(),
        logins,
        listServiceLines: () => OPS_PROVIDER_SNAPSHOT.listServiceLines(apiGet),
        getServiceLine: (sl) => fetchServiceLine(sl),
        getRoam: (sl) => getRoamRestriction(sl),
        getObligations: () => apiGet(OPS_PROVIDER_READS.URLS.obligations),
        getBilling: () => apiGet("/api/webagg/v1/public/subscriptions/query?limit=1"),
        queryTickets: (page, limit) => queryTickets(page, limit),
        getTicket: (reference) => getTicketExternal(reference),
        // Subscription/data-block evidence doors (read-only, additive). The
        // data pool is read only when a line names one; change-options is the
        // OPTIONAL offers discovery — one extra GET per line — and stays OFF by
        // default so an inventory run adds no per-line call. Flipping it on is
        // a deliberate, owner-approved enrichment mode, not a per-run default.
        getDataPool: (poolId) => apiGet(OPS_PROVIDER_SNAPSHOT.DATA_POOL_URL(poolId)),
        getChangeOptions: (sl) => apiGet(OPS_PROVIDER_READS.URLS.changeOptions(sl)),
        changeOptionsEnabled: INVENTORY_CHANGE_OPTIONS_ENABLED,
        // The device's active alerts and the account's suspensions (owner,
        // 2026-11-20): the diagnostics report's own read-only doors — the one
        // telemetry-cache query and a GET — never a device command.
        getTelemetry: (deviceIds) => queryTelemetry(deviceIds),
        getSuspensions: () => apiGet(OPS_PROVIDER_READS.URLS.suspensions(accountBefore)),
      });
    } catch (e) {
      console.error("[Ops Inventory]", e);
      renderInventoryResult("error", null, accountBefore);
      ctx.status("error", "❌");
      notify(EXT_STRINGS.inventory_toast_error, false);
      return { ok: false };
    }
    // The page moved under the run: the result would describe where collection
    // started, not where we are now. Mark it stale and surface nothing.
    if (location.href !== launchHref) {
      renderInventoryResult("stale", null, accountBefore);
      ctx.status("error", "❌");
      notify(EXT_STRINGS.inventory_status_stale, false);
      return { ok: false, reason: "navigated_during_run" };
    }
    const outcome = inventoryOutcome(report);
    renderInventoryResult(outcome, report);
    try { await copyToClipboard(JSON.stringify(report, null, 2)); } catch {}
    if (outcome === "error") {
      ctx.status("error", "❌");
      notify(EXT_STRINGS.inventory_toast_error, false);
    } else {
      ctx.status("success", outcome === "partial" ? EXT_STRINGS.inventory_status_partial : EXT_STRINGS.inventory_status_complete);
      notify(outcome === "partial" ? EXT_STRINGS.inventory_toast_partial : EXT_STRINGS.inventory_toast_complete, outcome !== "partial");
    }
    return { ok: outcome !== "error", outcome, report };
  };

  // ---------- «تشخيص الحساب» (comprehensive diagnostics) ----------
  /*
   * The same two-audience node pattern as «تقرير الجرد»: a stable, top-level,
   * light-DOM region (`#levant-diagnostics-result`) Hermes reads by its state
   * attribute and its JSON, and a copy button for a person. It answers "is the
   * service working, and if not, why?" — every reads through the SAME door set
   * as the inventory report (the GETs and the one telemetry cache query), so it
   * adds no write and no new door. The report carries every condition with its
   * own evidence; an "active" subscription never hides a disabling one.
   */
  const DIAGNOSTICS_HOST_ID = "levant-diagnostics-result";
  const diagnosticsOutcome = (report) => {
    if (!report || report.account.account_changed) return "error";
    // `unreadable` is a source the collector read with a 200 but could not
    // understand — as partial as `error`/`unavailable`, never a clean complete.
    const bad = (s) => s === "error" || s === "unavailable" || s === "unreadable";
    return Object.values(report.sources || {}).some(bad) ? "partial" : "complete";
  };

  const renderDiagnosticsResult = (state, report, account) => {
    let host = document.getElementById(DIAGNOSTICS_HOST_ID);
    if (!host) {
      host = document.createElement("div");
      host.id = DIAGNOSTICS_HOST_ID;
      host.setAttribute("role", "region");
      host.setAttribute("aria-label", EXT_STRINGS.diagnostics_result_title);
      host.setAttribute("dir", "rtl");
      host.setAttribute("lang", "ar");
      host.style.cssText = "position:fixed;inset-block-end:16px;inset-inline-end:16px;z-index:2147483646;" +
        "max-width:min(92vw,520px);max-height:60vh;overflow:auto;background:#0f172a;color:#e2e8f0;" +
        "border:1px solid #f59e0b;border-radius:14px;padding:12px 14px;font:13px/1.5 system-ui,sans-serif;" +
        "box-shadow:0 10px 30px rgba(0,0,0,.4);";
      const head = document.createElement("div");
      head.style.cssText = "display:flex;align-items:center;justify-content:space-between;gap:10px;margin-block-end:8px;";
      const title = document.createElement("strong");
      title.textContent = EXT_STRINGS.diagnostics_result_title;
      const headEnd = document.createElement("div");
      headEnd.style.cssText = "display:flex;align-items:center;gap:8px;";
      const status = document.createElement("span");
      status.setAttribute("data-levant-diagnostics-status", "");
      status.setAttribute("role", "status");
      status.setAttribute("aria-live", "polite");
      status.style.cssText = "font-size:12px;opacity:.9;";
      // Dismiss the result panel. It is position:fixed and otherwise persists
      // until the page navigates; a run re-creates it, so removing is safe.
      const close = document.createElement("button");
      close.setAttribute("data-levant-diagnostics-close", "");
      close.type = "button";
      close.textContent = "✕";
      close.setAttribute("aria-label", EXT_STRINGS.diagnostics_close);
      close.title = EXT_STRINGS.diagnostics_close;
      close.style.cssText = "cursor:pointer;background:transparent;color:#e2e8f0;border:1px solid #475569;" +
        "border-radius:8px;width:26px;height:26px;line-height:1;font:14px system-ui,sans-serif;padding:0;flex:none;";
      close.addEventListener("click", () => host.remove());
      headEnd.append(status, close);
      head.append(title, headEnd);
      const copy = document.createElement("button");
      copy.setAttribute("data-levant-diagnostics-copy", "");
      copy.type = "button";
      copy.textContent = EXT_STRINGS.diagnostics_copy_json;
      copy.style.cssText = "margin-block-end:8px;cursor:pointer;background:#78350f;color:#fff7ed;border:1px solid #f59e0b;" +
        "border-radius:8px;padding:4px 10px;font:12px system-ui,sans-serif;";
      const pre = document.createElement("pre");
      pre.setAttribute("data-levant-diagnostics-json", "");
      pre.style.cssText = "margin:0;white-space:pre-wrap;word-break:break-word;background:#0b1220;" +
        "border-radius:8px;padding:8px;max-height:40vh;overflow:auto;";
      copy.addEventListener("click", () => { copyToClipboard(pre.textContent || ""); notify(EXT_STRINGS.diagnostics_copied, true); });
      host.append(head, copy, pre);
      document.body.appendChild(host);
    }
    const statusText = {
      running: EXT_STRINGS.diagnostics_status_running,
      complete: EXT_STRINGS.diagnostics_status_complete,
      partial: EXT_STRINGS.diagnostics_status_partial,
      stale: EXT_STRINGS.diagnostics_status_stale,
      error: report && report.account && report.account.account_changed
        ? EXT_STRINGS.diagnostics_status_account_changed : EXT_STRINGS.diagnostics_status_error,
    }[state] || state;
    host.setAttribute("data-levant-diagnostics-state", state);
    host.setAttribute("data-levant-diagnostics-version", String(OPS_DIAGNOSTICS.REPORT_VERSION));
    const about = account || (report && report.account ? report.account.account_number : null);
    host.setAttribute("data-levant-diagnostics-account", about || "");
    host.setAttribute("data-levant-diagnostics-href", location.href);
    if (report && report.starlink_summary) host.setAttribute("data-levant-diagnostics-effect", report.starlink_summary.account_effect || "");
    const statusEl = host.querySelector("[data-levant-diagnostics-status]");
    if (statusEl) statusEl.textContent = statusText;
    const pre = host.querySelector("[data-levant-diagnostics-json]");
    if (pre) pre.textContent = report ? JSON.stringify(report, null, 2) : "";
  };

  // Stale-result safety, as for the inventory node: a navigation away from the
  // page a diagnostic was produced on invalidates it (keyed on the HREF).
  routeWatchers.push(() => {
    const host = document.getElementById(DIAGNOSTICS_HOST_ID);
    if (!host || host.getAttribute("data-levant-diagnostics-state") === "running") return;
    const producedOn = host.getAttribute("data-levant-diagnostics-href") || "";
    if (producedOn && producedOn !== location.href) {
      host.setAttribute("data-levant-diagnostics-state", "stale");
      const st = host.querySelector("[data-levant-diagnostics-status]");
      if (st) st.textContent = EXT_STRINGS.diagnostics_status_stale;
      const pre = host.querySelector("[data-levant-diagnostics-json]");
      if (pre) pre.textContent = "";
    }
  });

  const runDiagnosticsAction = async (ctx) => {
    ctx.status("loading", EXT_STRINGS.diagnostics_status_running);
    const launchHref = location.href;
    let report;
    let accountBefore = null;
    try {
      accountBefore = await pinnedProviderAccountNumber();
      renderDiagnosticsResult("running", null, accountBefore);
      const logins = Array.from(new Set(
        ((await OPS_PROVIDER_SNAPSHOT.collectAliasEvidence(apiGet)).evidence || [])
          .map((e) => e && typeof e.email === "string" ? e.email : null).filter(Boolean),
      ));
      report = await OPS_DIAGNOSTICS.collect({
        now: Date.now(),
        extensionVersion: chrome.runtime.getManifest().version,
        accountNumberBefore: accountBefore,
        accountNumberAfter: () => pinnedProviderAccountNumber(),
        logins,
        listServiceLines: () => OPS_PROVIDER_SNAPSHOT.listServiceLines(apiGet),
        getServiceLine: (sl) => fetchServiceLine(sl),
        getRoam: (sl) => getRoamRestriction(sl),
        getObligations: () => apiGet(OPS_PROVIDER_READS.URLS.obligations),
        getSuspensions: () => apiGet(OPS_PROVIDER_READS.URLS.suspensions(accountBefore)),
        getTelemetry: (deviceIds) => queryTelemetry(deviceIds),
      });
    } catch (e) {
      console.error("[Ops Diagnostics]", e);
      renderDiagnosticsResult("error", null, accountBefore);
      ctx.status("error", "❌");
      notify(EXT_STRINGS.diagnostics_toast_error, false);
      return { ok: false };
    }
    if (location.href !== launchHref) {
      renderDiagnosticsResult("stale", null, accountBefore);
      ctx.status("error", "❌");
      notify(EXT_STRINGS.diagnostics_status_stale, false);
      return { ok: false, reason: "navigated_during_run" };
    }
    const outcome = diagnosticsOutcome(report);
    renderDiagnosticsResult(outcome, report);
    try { await copyToClipboard(JSON.stringify(report, null, 2)); } catch {}
    if (outcome === "error") {
      ctx.status("error", "❌");
      notify(EXT_STRINGS.diagnostics_toast_error, false);
    } else {
      ctx.status("success", outcome === "partial" ? EXT_STRINGS.diagnostics_status_partial : EXT_STRINGS.diagnostics_status_complete);
      notify(outcome === "partial" ? EXT_STRINGS.diagnostics_toast_partial : EXT_STRINGS.diagnostics_toast_complete, outcome !== "partial");
    }
    return { ok: outcome !== "error", outcome, report };
  };

  // ---------- Pull account numbers ----------
  // Reads the account-contact endpoint and hands back every accountNumber
  // as a spreadsheet file. Read-only: one GET per page, nothing is written.
  //
  // The same endpoint already feeds buildAccountInfo() above, so its shape is
  // known — `content` is an ARRAY of account rows, not a single object.
  const ACCOUNTS_ENDPOINT = "/api/accounts/v3/accounts/contact";
  const ACCOUNTS_PAGE_LIMIT = 200;
  // A stop so a paging bug cannot spin forever against the live API. At the
  // limit above this is 10,000 accounts — far past anything real here.
  const ACCOUNTS_MAX_PAGES = 50;

  const fetchAllAccountNumbers = async () => {
    const seen = new Set();
    const ordered = [];

    for (let page = 0; page < ACCOUNTS_MAX_PAGES; page++) {
      const j = await apiGet(
        `${ACCOUNTS_ENDPOINT}?page=${page}&limit=${ACCOUNTS_PAGE_LIMIT}`,
      );
      const rows = j && Array.isArray(j.content) ? j.content
        : j && j.content ? [j.content]
        : [];
      if (rows.length === 0) break;

      let added = 0;
      for (const r of rows) {
        const n = r && r.accountNumber ? String(r.accountNumber).trim() : "";
        if (!n || seen.has(n)) continue;
        seen.add(n);
        ordered.push(n);
        added += 1;
      }

      // Two independent stops, because we do not know that this endpoint
      // honours `page` at all. If it ignores the parameter it returns the
      // same rows every time — `added === 0` catches that on the second
      // request. A short page means we reached the end the normal way.
      if (added === 0) break;
      if (rows.length < ACCOUNTS_PAGE_LIMIT) break;
    }

    return ordered;
  };

  // ---------- Minimal .xlsx writer ----------
  // An .xlsx is a zip of XML parts. Writing the five parts Excel needs is a
  // page of code; bundling a spreadsheet library to do it would ship a new
  // dependency to every employee for one column of text.
  //
  // Entries are STORED (uncompressed). Excel accepts that, which keeps this
  // to a CRC and some little-endian headers instead of a deflate.

  const CRC_TABLE = (() => {
    const t = new Uint32Array(256);
    for (let i = 0; i < 256; i++) {
      let c = i;
      for (let k = 0; k < 8; k++) c = c & 1 ? 0xedb88320 ^ (c >>> 1) : c >>> 1;
      t[i] = c >>> 0;
    }
    return t;
  })();

  const crc32 = (bytes) => {
    let c = 0xffffffff;
    for (let i = 0; i < bytes.length; i++) {
      c = CRC_TABLE[(c ^ bytes[i]) & 0xff] ^ (c >>> 8);
    }
    return (c ^ 0xffffffff) >>> 0;
  };

  const concatBytes = (...arrays) => {
    let total = 0;
    for (const a of arrays) total += a.length;
    const out = new Uint8Array(total);
    let at = 0;
    for (const a of arrays) { out.set(a, at); at += a.length; }
    return out;
  };

  const u16 = (v) => new Uint8Array([v & 0xff, (v >>> 8) & 0xff]);
  const u32 = (v) =>
    new Uint8Array([v & 0xff, (v >>> 8) & 0xff, (v >>> 16) & 0xff, (v >>> 24) & 0xff]);

  const zipStore = (files) => {
    const enc = new TextEncoder();
    const body = [];
    const directory = [];
    let offset = 0;

    // 1980-01-01 00:00, fixed. A zero date is outside the DOS range some
    // readers validate, and nothing here needs a real timestamp — a stable
    // one also makes two exports of the same list byte-identical.
    const dosTime = u16(0);
    const dosDate = u16(0x0021);

    for (const f of files) {
      const name = enc.encode(f.name);
      const data = enc.encode(f.data);
      const crc = u32(crc32(data));
      const size = u32(data.length);

      const local = concatBytes(
        u32(0x04034b50), u16(20), u16(0), u16(0), dosTime, dosDate,
        crc, size, size, u16(name.length), u16(0), name,
      );
      body.push(local, data);

      directory.push(concatBytes(
        u32(0x02014b50), u16(20), u16(20), u16(0), u16(0), dosTime, dosDate,
        crc, size, size, u16(name.length), u16(0), u16(0), u16(0), u16(0),
        u32(0), u32(offset), name,
      ));

      offset += local.length + data.length;
    }

    const central = concatBytes(...directory);
    const eocd = concatBytes(
      u32(0x06054b50), u16(0), u16(0), u16(files.length), u16(files.length),
      u32(central.length), u32(offset), u16(0),
    );

    return concatBytes(...body, central, eocd);
  };

  const xmlEscape = (v) =>
    String(v == null ? "" : v)
      .replace(/&/g, "&amp;")
      .replace(/</g, "&lt;")
      .replace(/>/g, "&gt;");

  const XML_HEAD = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>';
  const NS_MAIN = "http://schemas.openxmlformats.org/spreadsheetml/2006/main";
  const NS_REL = "http://schemas.openxmlformats.org/officeDocument/2006/relationships";

  // One column of values, with A:C merged on every row including the header.
  // The value of a merged range lives in its top-left cell — B and C are
  // written as nothing at all, which is what Excel expects.
  const buildAccountsWorkbook = (numbers) => {
    const values = ["accountNumber", ...numbers];

    const rows = values
      .map((v, i) =>
        `<row r="${i + 1}"><c r="A${i + 1}" t="inlineStr"><is><t>${xmlEscape(v)}</t></is></c></row>`,
      )
      .join("");

    const merges = values
      .map((_, i) => `<mergeCell ref="A${i + 1}:C${i + 1}"/>`)
      .join("");

    // Widths chosen so the merged A:C is wide enough for a full account
    // number without the reader having to drag a column edge.
    const sheet =
      `${XML_HEAD}<worksheet xmlns="${NS_MAIN}">` +
      '<cols><col min="1" max="3" width="14" customWidth="1"/></cols>' +
      `<sheetData>${rows}</sheetData>` +
      // mergeCells must follow sheetData — the schema fixes this order, and
      // Excel reports the file as corrupt if it comes first.
      `<mergeCells count="${values.length}">${merges}</mergeCells>` +
      "</worksheet>";

    return zipStore([
      {
        name: "[Content_Types].xml",
        data:
          `${XML_HEAD}<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">` +
          '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>' +
          '<Default Extension="xml" ContentType="application/xml"/>' +
          '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>' +
          '<Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>' +
          '<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>' +
          "</Types>",
      },
      {
        name: "_rels/.rels",
        data:
          `${XML_HEAD}<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">` +
          `<Relationship Id="rId1" Type="${NS_REL}/officeDocument" Target="xl/workbook.xml"/>` +
          "</Relationships>",
      },
      {
        name: "xl/workbook.xml",
        data:
          `${XML_HEAD}<workbook xmlns="${NS_MAIN}" xmlns:r="${NS_REL}">` +
          '<sheets><sheet name="Accounts" sheetId="1" r:id="rId1"/></sheets>' +
          "</workbook>",
      },
      {
        name: "xl/_rels/workbook.xml.rels",
        data:
          `${XML_HEAD}<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">` +
          `<Relationship Id="rId1" Type="${NS_REL}/worksheet" Target="worksheets/sheet1.xml"/>` +
          `<Relationship Id="rId2" Type="${NS_REL}/styles" Target="styles.xml"/>` +
          "</Relationships>",
      },
      {
        // Excel tolerates a missing styles part far less reliably than the
        // spec suggests, so the smallest legal one ships rather than none.
        name: "xl/styles.xml",
        data:
          `${XML_HEAD}<styleSheet xmlns="${NS_MAIN}">` +
          '<fonts count="1"><font><sz val="11"/><name val="Calibri"/></font></fonts>' +
          '<fills count="2"><fill><patternFill patternType="none"/></fill>' +
          '<fill><patternFill patternType="gray125"/></fill></fills>' +
          '<borders count="1"><border/></borders>' +
          '<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>' +
          '<cellXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/></cellXfs>' +
          "</styleSheet>",
      },
      { name: "xl/worksheets/sheet1.xml", data: sheet },
    ]);
  };

  // The file is named after the signed-in mailbox — `bg-18@…` becomes
  // `bg-18.xlsx` — so an export is identifiable without opening it.
  //
  // Two endpoints are tried in order. The first is the one the account page
  // actually calls today; the second is what buildAccountInfo() above has
  // been using. They return the same shape and one of them is stale, but
  // which is not something this code can decide, so it accepts either.
  const USER_ENDPOINTS = ["/api/auth-rp/auth/user", "/api/auth/auth/user"];

  const readEmail = (j) => {
    if (!j) return "";
    if (j.email) return String(j.email).trim();
    if (j.content && j.content.email) return String(j.content.email).trim();
    return "";
  };

  const fetchSignedInEmail = async () => {
    for (const url of USER_ENDPOINTS) {
      try {
        const email = readEmail(await apiGet(url));
        if (email) return email;
      } catch {
        // Try the next one. A name is a convenience — losing it must not
        // cost the export, which is why nothing rethrows here.
      }
    }
    return "";
  };

  const accountsFileName = async () => {
    const local = (await fetchSignedInEmail()).split("@")[0].trim();

    // A mailbox name is not a filename. Anything a filesystem rejects or
    // reads as a path is dropped rather than escaped — `/`, `\` and a
    // leading `..` in a download name are the whole reason this is not
    // just a substring.
    const safe = local.replace(/[^A-Za-z0-9._-]/g, "").replace(/^\.+/, "");
    if (safe) return `${safe}.xlsx`;

    // No readable mailbox: fall back to a timestamp rather than shipping a
    // file called ".xlsx" or overwriting a previous export.
    const d = new Date();
    const p = (n) => String(n).padStart(2, "0");
    return `accounts-${d.getFullYear()}-${p(d.getMonth() + 1)}-${p(d.getDate())}-${p(d.getHours())}${p(d.getMinutes())}.xlsx`;
  };

  const downloadBytes = (filename, bytes, mime) => {
    const url = URL.createObjectURL(new Blob([bytes], { type: mime }));
    const a = document.createElement("a");
    a.href = url;
    a.download = filename;
    a.style.display = "none";
    document.body.appendChild(a);
    a.click();
    a.remove();
    // Revoked late: revoking synchronously can cancel the download in some
    // Chrome versions before it has read the blob.
    setTimeout(() => URL.revokeObjectURL(url), 10000);
  };

  const runExportAccountsAction = async (ctx) => {
    ctx.status("loading", "⏳ جاري السحب...");

    let numbers = null;
    try {
      numbers = await fetchAllAccountNumbers();
      if (numbers.length === 0) throw new Error("لا توجد أرقام حسابات في الاستجابة");

      downloadBytes(
        await accountsFileName(),
        buildAccountsWorkbook(numbers),
        "application/vnd.openxmlformats-officedocument.spreadsheetml.sheet",
      );
      ctx.status("success", `✅ ${numbers.length} حساب`);
      showToast(`تم تنزيل ${numbers.length} رقم حساب`, true);
    } catch (e) {
      console.error("[Ops Report] accounts export", e);

      // The fetch is the slow, rate-limited half. If it already succeeded and
      // only the file write failed, hand the list over through the clipboard
      // rather than making the user pull it again.
      if (numbers && numbers.length > 0) {
        try {
          await copyToClipboard(numbers.join("\n"));
          ctx.status("success", `📋 ${numbers.length} حساب`);
          showToast("تعذّر التنزيل — نُسخت الأرقام بدل ذلك", true);
        } catch {
          ctx.status("error", "❌ خطأ");
          showToast(e.message || "خطأ", false);
        }
      } else {
        ctx.status("error", "❌ خطأ");
        showToast(e.message || "خطأ", false);
      }
    }
  };

  // ---------- Add Billing Contact ----------
  //
  // The mailbox is chosen by LEVANT, not here.
  //
  // What this replaces: a 29-entry hand-maintained deny-list of
  // mailbox addresses, a fixed six-candidate list ending at the fifth child, and
  // a "first name not in the set" pick. None of that counted anything, because a
  // browser cannot: it sees one Starlink account, never the seventy-five sharing
  // its mailbox. Production proved the list wrong both ways — `bg.6` was blocked
  // while holding 74, and `bg.28.03` held 85 while not being on the list at all.
  //
  // So the client now says WHICH ACCOUNT and WHICH DAY, and the server says
  // which mailbox. There is no candidate construction below, and no `-05`
  // ceiling to run into.

  const FIXED_GIVEN_NAME = "Ahmad";
  const FIXED_PHONE = "+90 551 178 56 70";
  const FIXED_LOCALE = "en-US";
  const FIXED_ROLES = [1004];

  const normEmail = (e) => (e == null ? "" : String(e).trim().toLowerCase());

  /*
   * The account number and the billing day, from ONE authenticated response.
   *
   * They used to come from two endpoints through two independent parsers, and
   * the parsers disagreed about the payload: one expected `content` to possibly
   * be an array of results, while the real response is a single object holding
   * both values. The account number never resolved, and the failure surfaced as
   * a generic "تعذّر تنفيذ العملية" with no reason attached.
   *
   * The refusal carries a machine-readable reason now, and it is a refusal —
   * never a fallback to scraping storage for something account-shaped, which
   * would file a mailbox against whoever the browser last looked at.
   */
  const fetchAccountContext = async ({ fresh = false } = {}) => {
    /*
     * The account under the cursor, named by the address bar.
     *
     * This used to ask for a one-row page and take whatever came back. On a login
     * holding one account that is right by luck; on a login holding several it
     * is the FIRST account, not the one the operator has open — and BOTH the
     * identifier and the billing day were read off it. So the mailbox was
     * reserved against the wrong account on the wrong day, and where that first
     * account is one LEVANT does not hold, every attempt from that login came
     * back `account_not_matched` for an admin and an employee alike.
     *
     * Pinned now: ask Starlink about THIS account, and let the parser refuse
     * any document that is about a different one.
     */
    const pinned = OPS_ACCOUNT_CONTEXT.accountNumberFromUrl(location.href);
    /*
     * The filter is a HINT, never the guarantee.
     *
     * `?accountNumber=` is what the report path has always sent, and nothing in
     * this repository proves Starlink honours it — those callers read
     * `results[0]` regardless, so they would behave identically either way and
     * therefore demonstrate nothing. Correctness must not rest on an
     * unverified provider behaviour.
     *
     * So a page size travels with it. If the filter IS honoured we get the one
     * row and the page size costs nothing; if it is IGNORED we get a collection
     * wide enough to contain the pinned account, and `accountContext` finds the
     * exact row by number. If it is not in there, the answer is a refusal — the
     * parser never falls back to a row it was not asked for.
     *
     * `limit=2` when the URL names nothing: enough to SEE that the login holds
     * more than one account, which the parser then refuses rather than guesses.
     */
    const query = pinned
      ? `?accountNumber=${encodeURIComponent(pinned)}&limit=100`
      : "?limit=2";

    let payload = null;
    try {
      payload = await (fresh ? apiGetFresh : apiGet)("/api/accounts/v2/accounts" + query);
    } catch {
      const err = new Error("تعذّر قراءة بيانات الحساب من جلسة ستارلينك");
      err.reason = OPS_ACCOUNT_CONTEXT.REASON_UNREADABLE;
      throw err;
    }

    const context = OPS_ACCOUNT_CONTEXT.accountContext(payload, pinned);
    if (context.ok) return context;

    const message =
      context.reason === OPS_ACCOUNT_CONTEXT.REASON_NUMBER_MISSING
        ? "تعذّر تحديد رقم الحساب من جلسة ستارلينك"
        : context.reason === OPS_ACCOUNT_CONTEXT.REASON_DAY_MISSING
          ? "تعذّر تحديد يوم الفوترة من جلسة ستارلينك"
          : context.reason === OPS_ACCOUNT_CONTEXT.REASON_MISMATCH
            ? "جلسة ستارلينك ردّت ببيانات حساب آخر. افتح صفحة الحساب المطلوب وأعد المحاولة."
            : context.reason === OPS_ACCOUNT_CONTEXT.REASON_AMBIGUOUS
              ? "هذا الدخول يضم أكثر من حساب. افتح صفحة الحساب المطلوب وأعد المحاولة."
              : "تعذّر قراءة بيانات الحساب من جلسة ستارلينك";

    // The Arabic sentence is for the operator; `reason` is for whoever reads
    // the console at 2am. Losing the second one is what made the production
    // defect this replaces take a day to identify.
    const err = new Error(message);
    err.reason = context.reason;
    throw err;
  };

  /*
   * Every contact on the account, all pages, or a refusal by name: "no bg-
   * contact" and "exactly one contact with this address" are only true of the
   * WHOLE list (ops/billing-contact-access.js readAllContacts).
   */
  const fetchExistingContacts = async () => {
    const read = await OPS_BILLING_CONTACT_ACCESS.readAllContacts(async (page, limit) => {
      const j = await apiGetFresh("/api/webagg/v3/accounts/contacts?page=" + page + "&limit=" + limit);
      return j && j.content;
    });
    if (!read.ok) {
      const err = new Error("Unexpected contacts response");
      err.reason = read.reason;
      throw err;
    }
    return read.contacts;
  };

  // The last check before a billing write leaves. Its failure is marked: the
  // flow must not treat a request that never left as one whose answer was
  // lost (review 2026-11-20).
  const assertBillingLeaseBeforeSend = () => {
    try {
      assertBillingLease();
    } catch (e) {
      const err = e instanceof Error ? e : new Error(String(e));
      err.notSent = true;
      throw err;
    }
  };

  const postBillingContact = async (email) => {
    assertBillingLeaseBeforeSend();
    const familyName = String(email).split("@")[0].toUpperCase();
    const payload = {
      name: FIXED_GIVEN_NAME + " " + familyName,
      givenName: FIXED_GIVEN_NAME,
      familyName: familyName,
      roles: FIXED_ROLES.slice(),
      email: email,
      phoneNumber: FIXED_PHONE,
      locale: FIXED_LOCALE,
    };
    const res = await fetch("/api/webagg/v3/accounts/contacts", {
      method: "POST",
      credentials: "include",
      headers: {
        "Content-Type": "application/json",
        Accept: "application/json",
      },
      body: JSON.stringify(payload),
    });
    const body = await res.json().catch(() => null);
    const state = OPS_BILLING_REPLACEMENT.answer(res.status, body);
    return { state, reason: state === "refused" ? OPS_BILLING_REPLACEMENT.refusalReason(res.status, body) : null };
  };

  /*
   * Billing (1004) + Technical (1002) on the billing contact — owner ruling
   * 2026-11-16, the rules in ops/billing-contact-access.js. The write sends
   * the contact's OWN roles plus what is missing (a fresh read computed it),
   * so repeating it after a lost answer can only set the same set again; the
   * read after it decides what happened.
   */
  const putBillingContactRoles = async (contactId, payload) => {
    assertBillingLeaseBeforeSend();
    const res = await fetch(
      "/api/webagg/v3/accounts/contacts/" + encodeURIComponent(contactId) + "/access",
      {
        method: "PUT",
        credentials: "include",
        headers: { "Content-Type": "application/json", Accept: "application/json" },
        body: JSON.stringify(payload),
      },
    );
    const body = await res.json().catch(() => null);
    const state = OPS_BILLING_CONTACT_ACCESS.answer(res.status, body);
    return { state, reason: state === "refused" ? OPS_BILLING_REPLACEMENT.refusalReason(res.status, body) : null };
  };

  /*
   * The create guard (ops/billing-replacement.js): one per provider account,
   * saved and read back BEFORE a POST, so a create whose answer was lost is
   * waited for and never sent twice. Another account's guard never blocks
   * this one — the old single global journal did (M1864, 2026-11-20).
   */
  const BILLING_CREATE_GUARD_PREFIX = "opsBillingCreateGuard:";
  const billingCreateGuard = {
    read: async (account) => {
      assertBillingLease();
      const key = BILLING_CREATE_GUARD_PREFIX + account;
      const value = (await chrome.storage.local.get(key))[key];
      return value && typeof value === "object" && typeof value.email === "string" && Number.isFinite(value.at) ? value : null;
    },
    write: async (account, record) => {
      assertBillingLease();
      const key = BILLING_CREATE_GUARD_PREFIX + account;
      await chrome.storage.local.set({ [key]: record });
      const saved = (await chrome.storage.local.get(key))[key];
      if (!saved || saved.email !== record.email || saved.at !== record.at) throw new Error("billing_guard_not_saved");
      assertBillingLease();
    },
    clear: async (account) => {
      assertBillingLease();
      await chrome.storage.local.remove(BILLING_CREATE_GUARD_PREFIX + account);
    },
  };

  /*
   * Journals older builds kept (0.23.x, and the unreleased review builds),
   * settled for THIS account by the read the flow has just made — never
   * another account's, and never by replaying what they describe.
   */
  const LEGACY_BILLING_KEYS = ["opsPendingBillingReplacement", "opsPendingBillingAccess"];
  const LEGACY_BILLING_PREFIXES = ["opsBillingReplacementV2:", "opsPendingBillingAccessV2:"];
  const settleLegacyBilling = async (account, rows) => {
    assertBillingLease();
    const bag = await chrome.storage.local.get(null);
    const own = Object.keys(bag).filter((key) => {
      const value = bag[key];
      if (LEGACY_BILLING_KEYS.includes(key)) {
        return Boolean(value) && typeof value === "object" && (value.account === account || value.providerAccountNumber === account);
      }
      return LEGACY_BILLING_PREFIXES.some((prefix) => key.startsWith(prefix))
        && (key.endsWith(":" + account) || key.includes(":" + account + ":"));
    });
    for (const key of own) {
      // The read above decides, at once. These records come from a build that
      // is no longer running (reloading the extension ended its requests), so
      // turning one into a five-minute wait only delayed the fix: M1864's
      // first Sync on 0.24.0 waited for an attempt that had never created
      // anything (2026-11-20).
      assertBillingLease();
      await chrome.storage.local.remove(key);
      console.warn("[Ops] billing: an older build's journal was settled by a fresh read", key);
    }
  };

  /** The device, the logins and the account the billing flow is pinned to. */
  const billingContextNow = async () => {
    const logins = await OPS_PROVIDER_SNAPSHOT.collectAliasEvidence(apiGet);
    if (logins.failed) {
      const err = new Error(EXT_STRINGS.ops_login_unreadable);
      err.reason = "starlink_login_unreadable";
      throw err;
    }
    let identity = null;
    try {
      identity = await fetchDeviceIdentity();
    } catch (e) {
      // Not a stop: the login names the account. Kept for the console.
      console.warn("[Ops] billing without device evidence", e && e.reason);
    }
    const { accountNumber } = await fetchAccountContext({ fresh: true });
    return {
      providerAccountNumber: accountNumber,
      aliasEvidence: logins.evidence,
      device: identity,
      serviceLineId: findServiceLineId(),
      accountReference: identity ? identity.accountReferenceId : OPS_ACCOUNT_CONTEXT.accountNumberFromUrl(location.href),
    };
  };

  /** The billing events, each with its role names or mailbox — never anything else. */
  const reportBillingEvent = (event, context, correlationId) => {
    if (event.kind === "roles") {
      return reportOperation({
        operation: OPS_OPERATION_EVENTS.OPERATIONS.BILLING_CONTACT_ACCESS,
        occurredAt: event.occurredAt,
        correlationId,
        // Success only when Starlink accepted THIS write and the read shows it;
        // roles present after a refusal or a lost answer may be somebody else's.
        result: event.state === "added" ? OPS_OPERATION_EVENTS.RESULTS.SUCCESS
          : event.state === "refused" ? OPS_OPERATION_EVENTS.RESULTS.FAILURE : OPS_OPERATION_EVENTS.RESULTS.VERIFICATION_UNKNOWN,
        previousValue: OPS_BILLING_CONTACT_ACCESS.roleNames(event.before),
        newValue: OPS_BILLING_CONTACT_ACCESS.roleNames(event.after),
        errorCode: event.state === "added" ? null : event.reason || event.state,
      }, context);
    }
    if (event.kind === "create") {
      const success = event.state === "accepted" && event.verified === true;
      return reportOperation({
        operation: OPS_OPERATION_EVENTS.OPERATIONS.BILLING_CONTACT_CREATE,
        occurredAt: event.occurredAt,
        correlationId,
        newValue: event.email,
        result: success ? OPS_OPERATION_EVENTS.RESULTS.SUCCESS
          : event.state === "refused" && event.verified !== true ? OPS_OPERATION_EVENTS.RESULTS.FAILURE : OPS_OPERATION_EVENTS.RESULTS.VERIFICATION_UNKNOWN,
        errorCode: success ? null : event.reason || "provider_outcome_unknown",
      }, context);
    }
    const flags = {
      createAccepted: event.createAccepted === true,
      deleteAccepted: event.deleteAccepted === true,
      readbackVerified: event.readbackVerified === true,
      recovered: event.recovered === true,
    };
    return reportOperation({
      operation: OPS_OPERATION_EVENTS.OPERATIONS.BILLING_CONTACT_REPLACE,
      occurredAt: event.occurredAt,
      correlationId,
      result: OPS_OPERATION_EVENTS.replacementResult(flags),
      previousValue: event.previous,
      newValue: event.email,
      details: {
        replacement_create_accepted: flags.createAccepted,
        replacement_delete_accepted: flags.deleteAccepted,
        replacement_readback_verified: flags.readbackVerified,
        replacement_recovered: flags.recovered,
      },
    }, context);
  };

  /*
   * The effects the billing flow runs on, pinned to ONE provider account:
   * every read and write first proves the lease is still this action's, and
   * every write first proves — by a fresh read — that the page is still on
   * the account the flow began on.
   */
  const billingIo = (context, correlationId) => {
    const pinned = context.providerAccountNumber;
    const freshAccount = async () => {
      assertBillingLease();
      const current = await fetchAccountContext({ fresh: true });
      assertBillingLease();
      if (current.accountNumber !== pinned) {
        const err = new Error(EXT_STRINGS.ops_billing_flow_account_changed);
        err.reason = "account_changed";
        throw err;
      }
      return current;
    };
    return {
      access: OPS_BILLING_CONTACT_ACCESS,
      held: () => assertBillingLease(),
      now: () => Date.now(),
      wait: (ms) => new Promise((resolve) => setTimeout(resolve, ms)),
      account: freshAccount,
      beforeWrite: async () => { await freshAccount(); },
      contacts: async () => {
        assertBillingLease();
        const rows = await fetchExistingContacts();
        assertBillingLease();
        return rows;
      },
      allocate: async (billingDay) => {
        assertBillingLease();
        const r = await ops("opsReserveBilling", { identity: context.device, aliasEvidence: context.aliasEvidence, billingDay });
        return r && r.ok
          ? { ok: true, outcome: r.outcome, email: r.billingEmail, reservationId: r.reservationId || null, expiresAt: r.expiresAt || null }
          : { ok: false, message: (r && r.message) || null };
      },
      verify: async (allocation) => {
        await freshAccount();
        return ops("opsVerifyBillingAllocation", {
          identity: context.device,
          aliasEvidence: context.aliasEvidence,
          billingDay: allocation.billingDay,
          expectedBillingEmail: allocation.email,
          expectedOutcome: allocation.outcome,
          reservationId: allocation.outcome === "reserved" ? allocation.reservationId : null,
        });
      },
      commit: (reservationId) => commitWithRetry(reservationId),
      release: async (reservationId, reason) => {
        assertBillingLease();
        return ops("opsReleaseBilling", { reservationId, reason });
      },
      create: postBillingContact,
      putRoles: putBillingContactRoles,
      remove: async (subjectId) => {
        assertBillingLeaseBeforeSend();
        return OPS_BILLING_REPLACEMENT.deleteContact(fetch, subjectId);
      },
      guard: billingCreateGuard,
      legacy: { settle: settleLegacyBilling },
      report: (event) => reportBillingEvent(event, context, correlationId),
    };
  };

  /** Billing + Technical on ONE named contact (the kept one, a recovered create). */
  const ensureBillingContactAccess = async (email, billingContext, correlationId) => {
    let rows;
    try {
      rows = await fetchExistingContacts();
    } catch (e) {
      return { state: "unreadable", reason: (e && e.reason) || "contacts_unreadable" };
    }
    return OPS_BILLING_REPLACEMENT.ensureRoles(billingIo(billingContext, correlationId), email, rows);
  };

  /** One line for the employee: what the roles are now, or why that is not known. */
  const describeAccess = (access) => {
    if (!access) return "";
    // The code stays in the console; the employee reads its Arabic wording.
    if (access.reason) console.warn("[Ops] billing contact access", access.state, access.reason);
    const fill = (text) => OPS_SYNC_RESULT.fill(text, {
      roles: OPS_BILLING_CONTACT_ACCESS.roleNames(access.missing || []),
      reason: EXT_STRINGS["ops_billing_access_reason_" + access.reason] || EXT_STRINGS.ops_billing_access_reason_other,
    });
    switch (access.state) {
      case "complete": return EXT_STRINGS.ops_billing_access_complete;
      case "added": return fill(EXT_STRINGS.ops_billing_access_added);
      case "present": return EXT_STRINGS.ops_billing_access_present;
      case "refused": return fill(EXT_STRINGS.ops_billing_access_refused);
      case "unknown": return fill(EXT_STRINGS.ops_billing_access_unknown);
      default: return fill(EXT_STRINGS.ops_billing_access_unreadable);
    }
  };

  /** Both roles stand, read back — the only answer that is not a finding. */
  const accessSettled = (access) => Boolean(access && ["complete", "added", "present"].includes(access.state));

  /*
   * One sentence for the employee about the billing contact as the last read
   * showed it: what changed, or why nothing did — and never "sent" for a
   * request that did not leave (the M1864 toast, 2026-11-20). The code stays
   * on the console and on the «تنفيذ الكل» evidence.
   */
  const describeBilling = (result) => {
    if (!result) return "";
    if (result.reason) console.warn("[Ops] billing", result.state, result.reason);
    const S = EXT_STRINGS;
    const list = (emails) => (Array.isArray(emails) && emails.length ? emails.join("، ") : "—");
    const fill = (key, values = {}) => OPS_SYNC_RESULT.fill(S[key], {
      email: result.email || result.target || "—",
      old: list(result.remaining || result.replaced || result.observed),
      starlink: list(result.sameDay || result.observed),
      extra: list(result.sameDay),
      ...values,
    });
    if (result.state === "complete") {
      if (Array.isArray(result.replaced) && result.replaced.length) return fill("ops_billing_flow_replaced", { old: list(result.replaced) });
      if (result.created) return fill("ops_billing_flow_created");
      // Roles this run added (or found added) on a contact that already stood.
      return ["added", "present"].includes(result.access && result.access.state)
        ? fill("ops_billing_flow_correct") + "\n" + describeAccess(result.access)
        : fill("ops_billing_flow_correct");
    }
    if (result.state === "missing") return S.ops_billing_flow_missing;
    if (result.state === "mismatch_same_day") return fill("ops_billing_flow_same_day");
    switch (result.reason) {
      case "mfa_required":
        return result.step === "delete" ? fill("ops_billing_flow_mfa_delete")
          : result.step === "roles" ? fill("ops_billing_flow_mfa_roles") : fill("ops_billing_flow_mfa_create");
      case "create_refused": return fill("ops_billing_flow_create_refused");
      case "create_accepted_not_listed":
        return fill("ops_billing_flow_create_accepted_not_listed", {
          minutes: String(Math.max(1, Math.ceil((result.retryAfterMs || OPS_BILLING_REPLACEMENT.SETTLE_MS) / 60000))),
        });
      case "create_unconfirmed":
        return fill("ops_billing_flow_create_unconfirmed", {
          minutes: String(Math.max(1, Math.ceil((result.retryAfterMs || OPS_BILLING_REPLACEMENT.SETTLE_MS) / 60000))),
        });
      case "roles_not_settled": return describeAccess(result.access);
      case "delete_refused": return fill("ops_billing_flow_delete_refused");
      case "delete_unconfirmed": return fill("ops_billing_flow_delete_unconfirmed");
      case "old_contact_unsafe": return fill("ops_billing_flow_old_unsafe", { old: list(result.unsafe) });
      case "target_ambiguous": return fill("ops_billing_flow_ambiguous");
      case "extra_same_day": return fill("ops_billing_flow_extra_same_day");
      case "levant_mailbox_differs": return fill("ops_billing_flow_levant_differs");
      case "same_day_changed": return fill("ops_billing_flow_same_day_changed");
      case "allocation_failed": return result.message || S.ops_billing_flow_allocation_failed;
      case "allocation_not_verified":
      case "allocation_wrong_day": return S.ops_billing_flow_allocation_unverified;
      case "commit_failed": return fill("ops_billing_flow_commit_failed");
      case "target_not_verified":
      case "final_readback_failed": return fill("ops_billing_flow_unverified");
      case "billing_pending":
      case "billing_review": return S.ops_billing_flow_pending;
      default:
        // Whether a Starlink write had already left decides the sentence.
        return OPS_SYNC_RESULT.fill(result.sentAny ? S.ops_billing_flow_interrupted : S.ops_billing_flow_unreadable, {
          reason: S["ops_billing_access_reason_" + result.reason] || S.ops_billing_access_reason_other,
        });
    }
  };

  /** The billing flow's verdict as the action's result, or a refusal that says why. */
  const billingOutcome = (result, context, correlationId) => {
    if (result.state !== "complete") {
      const err = new Error(describeBilling(result));
      err.reason = result.reason || result.state;
      err.billingStateMismatch = result.state === "mismatch_same_day";
      throw err;
    }
    const replaced = Array.isArray(result.replaced) && result.replaced.length > 0;
    return {
      created: Boolean(result.created) && !replaced,
      replaced,
      email: result.email,
      access: result.access,
      text: describeBilling(result),
      correlationId,
      serviceLineId: context.serviceLineId,
    };
  };


  /*
   * The pending-commit record.
   *
   * Two systems and no shared transaction. The dangerous window is: LEVANT
   * reserves, Starlink creates the contact, and the commit request is lost. At
   * that instant Starlink has changed and LEVANT has not recorded it, and the
   * reservation will lapse in ten minutes and silently return a slot that is
   * really taken.
   *
   * So the record is written BEFORE the external write, and it is what stops a
   * second allocation for the same account until it resolves.
   */
  const PENDING_KEY = "opsPendingBillingCommit";

  const readPending = async () => {
    assertBillingLease();
    const bag = await chrome.storage.local.get(PENDING_KEY);
    const value = bag && bag[PENDING_KEY];
    if (value === undefined || value === null) return null;
    if (typeof value !== "object" || Array.isArray(value)) throw new Error("تعذرت قراءة عملية الفوترة المعلقة");
    return value;
  };
  const writePending = async (record) => { assertBillingLease(); await chrome.storage.local.set({ [PENDING_KEY]: record }); };
  const clearPending = async () => { assertBillingLease(); await chrome.storage.local.remove(PENDING_KEY); };

  /*
   * Creates whose hold expired before they could be resolved (review
   * 2026-11-19, N2). Moved here verbatim from the pending slot, so they block
   * billing on THEIR account only instead of on every account in the profile.
   * The shape is validated by ops/billing-recovery.js, and nothing in the
   * extension deletes an entry except a read that LEVANT's commit agrees with.
   */
  const REVIEW_KEY = "opsBillingCreateReview";
  const readReview = async () => { assertBillingLease(); return (await chrome.storage.local.get(REVIEW_KEY))[REVIEW_KEY]; };
  const writeReview = async (list) => { assertBillingLease(); await chrome.storage.local.set({ [REVIEW_KEY]: list }); };

  const commitWithRetry = async (reservationId) => {
    // Only transient outcomes are retried. A refusal is deterministic, and
    // retrying it just makes the operator wait for the same answer.
    let lastError = "";
    for (let attempt = 0; attempt < 3; attempt++) {
      assertBillingLease();
      const res = await ops("opsCommitBilling", { reservationId: reservationId });
      if (res && res.ok) return { ok: true };
      lastError = (res && res.error) || "commit_failed";
      if (!res || res.retryable !== true) return { ok: false, error: lastError };
      await new Promise((r) => setTimeout(r, 700 * (attempt + 1)));
    }
    return { ok: false, error: lastError };
  };

  /*
   * Resolve whatever the last run left behind, before starting a new one.
   *
   * A pending record that commits here costs the operator nothing; one that
   * cannot is surfaced rather than allocated over.
   */
  const billingRecovery = () => OPS_BILLING_RECOVERY.controller({
    read: readPending, write: writePending, clear: clearPending,
    readReview, writeReview,
    now: () => Date.now(),
    account: async () => (await fetchAccountContext()).accountNumber,
    contacts: fetchExistingContacts, post: postBillingContact,
    commit: commitWithRetry,
    release: (reservationId) => { assertBillingLease(); return ops("opsReleaseBilling", { reservationId, reason: "provider_write_failed" }); },
  });

  /*
   * The recovery protocol throws codes; the employee reads Arabic. The code
   * stays on `reason` (the «تنفيذ الكل» evidence and the console carry it), so
   * `billing_account_changed` no longer reaches a toast as English text.
   */
  const RECOVERY_MESSAGES = {
    billing_intent_not_saved: "ops_billing_intent_not_saved",
    billing_pending_exists: "ops_billing_pending_blocked",
    billing_review_pending: "ops_billing_pending_blocked",
    billing_review_unavailable: "ops_billing_review_unsafe",
    billing_review_unreadable: "ops_billing_review_unsafe",
    billing_review_not_saved: "ops_billing_review_unsafe",
    billing_review_conflict: "ops_billing_review_unsafe",
    billing_review_full: "ops_billing_review_unsafe",
    billing_review_changed: "ops_billing_review_unsafe",
    billing_pending_changed: "ops_billing_review_unsafe",
  };
  const billingRecoveryError = (e) => {
    const reason = e && e.reason;
    const text = reason === "billing_account_changed"
      ? (e.pendingAccount
        ? OPS_SYNC_RESULT.fill(EXT_STRINGS.ops_billing_pending_elsewhere, { account: e.pendingAccount })
        : EXT_STRINGS.ops_billing_pending_unpinned)
      : EXT_STRINGS[RECOVERY_MESSAGES[reason]];
    if (!text) return e;
    const err = new Error(text);
    err.reason = reason;
    return err;
  };
  const resolvePending = async () => {
    try { return await billingRecovery().recover(); } catch (e) { throw billingRecoveryError(e); }
  };

  /*
   * Starlink and LEVANT name different billing mailboxes: ask, never decide.
   *
   * Resolves "keep", "change" or "cancel". Only a same-day mailbox reaches
   * it (a wrong-day one is replaced without asking). Built from DOM nodes and
   * textContent; nothing here is HTML.
   */
  const askBillingMismatch = (details) =>
    new Promise((resolve) => {
      const overlay = document.createElement("div");
      overlay.id = "slrc-modal";
      overlay.setAttribute("role", "dialog");
      overlay.setAttribute("aria-modal", "true");
      // Named for a worker that must cancel it (0.23.1): what it is and why,
      // never the mailboxes themselves.
      overlay.setAttribute("data-levant-dialog", "billing_conflict");
      overlay.setAttribute("data-levant-dialog-reason", details.reason || "");

      const box = document.createElement("div");
      box.className = "slrc-modal-box";

      const title = document.createElement("h3");
      title.textContent = EXT_STRINGS.ops_billing_mismatch_title;
      box.appendChild(title);

      const row = (label, value) => {
        const line = document.createElement("p");
        const name = document.createElement("strong");
        name.textContent = label + ": ";
        line.appendChild(name);
        line.appendChild(document.createTextNode(value));
        box.appendChild(line);
      };
      row(
        EXT_STRINGS.ops_billing_mismatch_starlink,
        details.starlink.length ? details.starlink.join("، ") : EXT_STRINGS.ops_billing_mismatch_none,
      );
      row(EXT_STRINGS.ops_billing_mismatch_levent, details.levent || EXT_STRINGS.ops_billing_mismatch_none);
      row(EXT_STRINGS.ops_billing_mismatch_day, details.day ? String(details.day) : "—");

      let onKey = null;
      const finish = (choice) => {
        document.removeEventListener("keydown", onKey, true);
        overlay.remove();
        resolve(choice);
      };
      onKey = (e) => {
        if (e.key !== "Escape") return;
        e.stopPropagation();
        finish("cancel");
      };

      const action = (text, choice, primary) => {
        const b = document.createElement("button");
        b.type = "button";
        b.className = primary ? "slrc-modal-btn slrc-modal-primary" : "slrc-modal-btn";
        b.textContent = text;
        b.setAttribute("data-levant-choice", choice);
        // A decision is a person's: a click the page scripted is not one.
        b.addEventListener("click", (e) => { if (e.isTrusted || choice === "cancel") finish(choice); });
        return b;
      };
      const actions = document.createElement("div");
      actions.className = "slrc-modal-actions";
      const keep = action(EXT_STRINGS.ops_billing_keep, "keep", true);
      const change = action(EXT_STRINGS.ops_billing_change, "change", false);
      actions.appendChild(keep);
      actions.appendChild(change);
      actions.appendChild(action(EXT_STRINGS.ops_billing_cancel, "cancel", false));
      box.appendChild(actions);

      overlay.appendChild(box);
      document.addEventListener("keydown", onKey, true);
      document.body.appendChild(overlay);
      keep.focus();
    });

  let assertBillingLease = () => { throw new Error("لا توجد جلسة عملية فوترة فعالة"); };
  const withBillingLease = (fn) => OPS_BILLING_RECOVERY.exclusivePort(chrome.runtime, async (assertHeld) => {
    assertBillingLease = assertHeld;
    try { return await fn(); } finally { if (assertBillingLease === assertHeld) assertBillingLease = () => { throw new Error("انتهت جلسة عملية الفوترة"); }; }
  });
  const runBillingFlow = async () => withBillingLease(runBillingFlowLocked).catch((e) => { throw billingFlowFailure(e); });
  /*
   * A throw out of the billing flow (a lost lease, a storage or network
   * error) reaches «حساب الفوترة» and «تنفيذ الكل» as an Arabic sentence that
   * says whether a Starlink write had already left — never as raw English
   * (review 2026-11-20). Arabic messages, and their reasons, pass unchanged.
   */
  const billingFlowFailure = (e) => {
    if (e && typeof e.message === "string" && /[\u0600-\u06FF]/.test(e.message)) return e;
    const reason = (e && e.reason) || "billing_failed";
    const err = new Error(describeBilling({ state: "blocked", reason, sentAny: Boolean(e && e.sentAny) }));
    err.reason = reason;
    return err;
  };
  const runBillingFlowLocked = async () => {
    const resolved = await resolvePending();
    if (resolved.state === "pending" || resolved.state === "stale") {
      const p = resolved.pending;
      throw new Error(
        "عملية فوترة سابقة لم تُسجَّل بعد للحساب " +
          p.accountNumber +
          " (" +
          p.billingAccount +
          "). نتيجة العملية أو تسجيلها غير محسوم. لم نكرر الإضافة؛ يلزم التحقق قبل المتابعة.",
      );
    }
    // An expired create held for review on THIS account: what Starlink shows
    // now is said, nothing is created, reserved or released (review N2).
    if (resolved.state === "review") {
      const err = new Error(OPS_SYNC_RESULT.fill(EXT_STRINGS.ops_billing_pending_review, {
        mailbox: resolved.pending && resolved.pending.billingAccount,
        observed: EXT_STRINGS["ops_billing_pending_review_" + resolved.observed] || EXT_STRINGS.ops_billing_pending_review_not_read,
      }));
      err.reason = "billing_review";
      throw err;
    }
    if (resolved.state === "recovered") {
      const p = resolved.record;
      const logins = await OPS_PROVIDER_SNAPSHOT.collectAliasEvidence(apiGet);
      if (logins.failed) throw new Error(EXT_STRINGS.ops_login_unreadable);
      const context = { aliasEvidence: logins.evidence, serviceLineId: findServiceLineId(), providerAccountNumber: p.providerAccountNumber };
      const access = await ensureBillingContactAccess(p.billingEmail, context, crypto.randomUUID());
      return { created: false, email: p.billingEmail, recovered: true, access };
    }
    if (resolved.state === "refused") throw new Error("أُغلقت محاولة مرفوضة سابقة؛ افحص الحساب قبل بدء محاولة جديدة");

    // Names this run's billing events, and the LEVANT sync that follows a
    // success: the worker holds that sync until the event has arrived.
    const correlationId = crypto.randomUUID();

    showToast(EXT_STRINGS.ops_billing_flow_reading, true);
    /*
     * Three questions, three sources.
     *
     * WHICH ACCOUNT is the company login's: the signed-in Starlink emails go to
     * LEVANT raw and the server parses them — `ahmadsyria<N>` is N,
     * `ahmadsham<N>` is M<N>. WHICH DEVICE comes from the service line, as
     * validation. WHICH DAY it bills on is account context. LEVANT, never this
     * browser, then names the mailbox; the flow below makes Starlink hold it
     * (ops/billing-replacement.js).
     */
    const context = await billingContextNow();
    const io = billingIo(context, correlationId);
    let result = await OPS_BILLING_REPLACEMENT.reconcile(io, { mode: "billing" });

    if (result.state === "mismatch_same_day") {
      /*
       * Starlink holds a mailbox of the RIGHT day that is not LEVANT's, and
       * LEVANT's is not there: two systems disagree and the employee decides.
       * A WRONG-day mailbox never reaches this dialog — it is replaced (owner,
       * 2026-11-16: the mailbox day must match the billing day).
       *
       * KEEP gives the slot back with that reason on record and leaves
       * Starlink's contact; CHANGE reconciles again with that contact as the
       * one to replace; anything else gives the slot back and stops.
       */
      // The reason a worker reads on the dialog and the evidence, unchanged
      // since 0.23.1: LEVANT had a mailbox (it differs) or reserved one now.
      const mismatchReason = result.allocationOutcome === "already_assigned"
        ? OPS_BILLING_DECISION.REASON_DIFFERENT_MAILBOX
        : OPS_BILLING_DECISION.REASON_LEVENT_MISSING;
      const choice = await askBillingMismatch({
        starlink: result.sameDay,
        levent: result.target,
        day: result.billingDay,
        reason: mismatchReason,
      });
      await io.account();
      if (choice === "change") {
        result = await OPS_BILLING_REPLACEMENT.reconcile(io, { mode: "billing", replaceSameDay: result.sameDay });
      } else if (choice === "keep") {
        const decidedAt = new Date().toISOString();
        if (result.reservationId) await io.release(result.reservationId, "keep_starlink_mailbox");
        // A decision, not a provider write — recorded because it is the one
        // moment somebody chose to leave the two systems disagreeing.
        await reportOperation({
          operation: OPS_OPERATION_EVENTS.OPERATIONS.BILLING_CONTACT_KEEP,
          occurredAt: decidedAt,
          correlationId: correlationId,
          result: OPS_OPERATION_EVENTS.RESULTS.SUCCESS,
          previousValue: result.target,
          newValue: result.sameDay.join(", "),
        }, context);
        // The contact the employee kept IS the billing contact: it gets both
        // roles too — when it is one contact; two leave nothing to choose by.
        const access = result.sameDay.length === 1
          ? await ensureBillingContactAccess(result.sameDay[0], context, correlationId)
          : { state: "unreadable", reason: "contact_ambiguous" };
        return {
          created: false,
          email: result.sameDay.join(", "),
          kept: true,
          access: access,
          correlationId: correlationId,
          serviceLineId: context.serviceLineId,
        };
      } else {
        if (result.reservationId) await io.release(result.reservationId);
        const err = new Error(OPS_SYNC_RESULT.fill(EXT_STRINGS.ops_billing_flow_conflict_cancelled, {
          levant: result.target || "—",
          starlink: result.sameDay.join("، ") || "—",
        }));
        err.billingStateMismatch = true;
        err.reason = mismatchReason;
        throw err;
      }
    }
    return billingOutcome(result, context, correlationId);
  };

  const runBillingAction = async (ctx) => {
    ctx.status("loading", "⏳ جاري الإضافة...");
    try {
      const { created, email, recovered, replaced, kept, correlationId, serviceLineId, access, text } = await runBillingFlow();
      // The roles are their own outcome: a contact that exists is not undone
      // by a role that could not be added, and the toast says which is which.
      // A created or replaced contact already proved its roles by a read.
      const rolesLine = created || replaced ? "" : describeAccess(access);
      const rolesOk = accessSettled(access);
      const withRoles = (line) => (rolesLine ? `${line}\n${rolesLine}` : line);
      if (created || replaced || kept) {
        // A billing contact the sync reads back: LEVANT is synced after it,
        // durably, with this run's event first. Only the sync is ever retried
        // — the contact was created, replaced or kept once, above, and never again.
        const done = withRoles(kept ? EXT_STRINGS.ops_billing_kept : text);
        ctx.status(rolesOk ? "success" : "error",
          (replaced ? EXT_STRINGS.ops_billing_flow_status_replaced : created ? "✅ تمت الإضافة" : "✓ أُبقي الحالي") + (rolesOk ? "" : " — ⚠️ الصلاحيات ناقصة"));
        const sync = await followBillingContact(serviceLineId, correlationId,
          replaced ? "billing_contact_replace" : created ? "billing_contact_create" : "billing_contact_keep");
        const ok = rolesOk && (sync ? (sync.answered ? sync.view.ok : sync.queued) : true);
        showToast(sync ? `${done}\n${sync.view.text}` : done, ok, !!sync || !rolesOk);
      } else if (recovered) {
        // A commit left pending by an earlier run went through on this one.
        ctx.status(rolesOk ? "success" : "error", "✓ تم التسجيل" + (rolesOk ? "" : " — ⚠️ الصلاحيات ناقصة"));
        showToast(withRoles(`تم تسجيل حساب الفوترة المعلّق: ${email}`), rolesOk, !rolesOk);
      } else {
        ctx.status(rolesOk ? "success" : "error", "✓ موجود" + (rolesOk ? "" : " — ⚠️ الصلاحيات ناقصة"));
        showToast(text || withRoles(`حساب الفوترة موجود مسبقاً: ${email}`), rolesOk, !rolesOk);
      }
    } catch (e) {
      console.error("[Ops Report] add billing", e);
      ctx.status("error", "❌ خطأ");
      showToast(e.message || "فشل إنشاء حساب الفوترة", false);
    }
  };


  /**
   * The durable LEVANT sync after a successful billing contact create or
   * keep, or null when there is none to run: the server's sync is off, or no
   * service line can be named (Starlink's own read needs one). Standalone
   * button only — Execute All syncs once, at its end, after data sharing too.
   */
  const followBillingContact = async (serviceLineId, correlationId, operation) => {
    const caps = await ops("opsCapabilities");
    if (!(caps && caps.ok && caps.providerSync && caps.providerSync.mode !== "off")) return null;
    if (!serviceLineId) return { answered: false, queued: false, view: { ok: false, text: EXT_STRINGS.ops_service_line_missing } };
    return requestAutoSync(serviceLineId, correlationId, { operation: operation });
  };

  // ---------- Data Sharing Flow ----------
  const fetchDataSharingPreference = async (acc) => {
    const j = await apiGet(`/api/accounts/v2/accounts?accountNumber=${encodeURIComponent(acc)}`);
    let pref = j && j.content && j.content.dataSharingPreference;
    if (pref == null && j && j.content && Array.isArray(j.content.results)) {
      const hit = j.content.results.find((r) => r.dataSharingPreference != null);
      if (hit) pref = hit.dataSharingPreference;
    }
    return pref;
  };

  const updateDataSharingPreference = async () => {
    const res = await fetch("/api/accounts/v1/accounts/data-sharing-preference", {
      method: "PUT",
      credentials: "include",
      headers: {
        "Content-Type": "application/json",
        Accept: "application/json",
      },
      body: JSON.stringify(200),
    });
    if (!res.ok) {
      const text = await res.text();
      throw new Error(`HTTP ${res.status} - ${text}`);
    }
  };

  const runDataSharingFlow = async () => {
    // This PUTs a preference onto the account, so a stale identifier here is a
    // write against somebody else. Pinned, and refused when nothing can say.
    const acc = await pinnedProviderAccountNumber();
    if (!acc) throw new Error("فشل في جلب حالة مشاركة البيانات");

    let pref;
    try {
      pref = await fetchDataSharingPreference(acc);
    } catch {
      throw new Error("فشل في جلب حالة مشاركة البيانات");
    }
    const n = Number(pref);
    if (pref == null || !Number.isFinite(n)) throw new Error("قيمة مشاركة البيانات غير صالحة");

    if (n === 200) return { updated: false };
    if (n === 100) {
      const change = {
        operation: OPS_OPERATION_EVENTS.OPERATIONS.DATA_SHARING_CHANGE,
        previousValue: "100",
        newValue: "200",
      };
      let answeredAt;
      try {
        await updateDataSharingPreference();
        answeredAt = new Date().toISOString();
      } catch (e) {
        const refusedAt = new Date().toISOString();
        console.error("[Ops Report] data-sharing PUT failed", e);
        await reportOperation({ ...change, occurredAt: refusedAt, result: OPS_OPERATION_EVENTS.RESULTS.FAILURE, errorCode: "provider_refused" });
        throw new Error(
          `فشل في تحديث حالة مشاركة البيانات — ${e && e.message ? e.message : ""}`.trim(),
        );
      }
      await reportOperation({ ...change, occurredAt: answeredAt, result: OPS_OPERATION_EVENTS.RESULTS.SUCCESS });
      return { updated: true };
    }
    throw new Error("قيمة مشاركة البيانات غير صالحة");
  };

  const runDataSharingAction = async (ctx) => {
    ctx.status("loading", "⏳ جاري الفحص...");
    try {
      const { updated } = await runDataSharingFlow();
      ctx.status("success", "✅ تم");
      showToast(updated ? "تم إيقاف مشاركة البيانات بنجاح" : "مشاركة البيانات موقوفة بالفعل", true);
    } catch (e) {
      console.error("[Ops Report] data sharing", e);
      ctx.status("error", "❌ خطأ");
      showToast(e.message || "فشل في تحديث حالة مشاركة البيانات", false);
    }
  };

  // ---------- Temporary Pause Flow ----------
  const PAUSE_REASON = "i want to transfer my Starlink";
  const PAUSE_REASON_KEY = "LCL_CNC-1443-81330-75";

  const pauseSubscription = async (sl) => {
    const res = await fetch(
      `/api/webagg/v2/accounts/cancel-service/${encodeURIComponent(sl)}?returnEquipment=false`,
      {
        method: "DELETE",
        credentials: "include",
        headers: {
          "Content-Type": "application/json",
          Accept: "application/json",
        },
        body: JSON.stringify({
          isImmediate: false,
          reasonForCancellation: PAUSE_REASON,
          reasonForCancellationKey: PAUSE_REASON_KEY,
        }),
      },
    );
    const text = await res.text();
    let json = null;
    try {
      json = text ? JSON.parse(text) : null;
    } catch {
      /* keep raw text for the error below */
    }
    if (!res.ok || (json && json.isValid === false)) {
      const detail =
        (json && Array.isArray(json.errors) && json.errors[0] && (json.errors[0].message || json.errors[0].code)) ||
        text ||
        `HTTP ${res.status}`;
      const mfa = String(detail).includes("MFA_PROTECTED_ENDPOINT");
      const err = new Error(mfa ? "يتطلب تحقق إضافي (MFA) — نفّذ الإيقاف يدوياً من موقع Starlink" : "فشل الإيقاف المؤقت");
      err.httpStatus = res.status;
      err.providerCodes = OPS_REACTIVATION.errorCodes(json);
      err.reasonCode = mfa ? "mfa_required" : "provider_refused";
      throw err;
    }
    return {
      httpStatus: res.status,
      effectiveDate: json && json.content ? fmtShortDate(json.content) : "",
      // The date the scheduled stop lands, exactly as Starlink answered it —
      // what lets the later sync that finds the stop attribute it to this pause.
      effectiveAt: OPS_OPERATION_EVENTS.providerTimestamp(json && json.content),
    };
  };

  /*
   * The pause asks first. It used to fire on one click from the menu; a
   * shortcut or a panel button can reach it now, and a stray keystroke must
   * not stop somebody's service. Cancel has the focus, Escape cancels, and
   * nothing is sent until Confirm. Built from DOM nodes and textContent.
   *
   * Resolves true only on Confirm.
   */
  const askPause = ({ serviceLineId, accountReference }) =>
    new Promise((resolve) => {
      const overlay = document.createElement("div");
      overlay.id = "slrc-modal";
      overlay.setAttribute("role", "dialog");
      overlay.setAttribute("aria-modal", "true");

      const box = document.createElement("div");
      box.className = "slrc-modal-box";

      const title = document.createElement("h3");
      title.textContent = EXT_STRINGS.ops_pause_title;
      box.appendChild(title);
      overlay.setAttribute("aria-label", EXT_STRINGS.ops_pause_title);

      const intro = document.createElement("p");
      intro.className = "slrc-modal-warning";
      intro.textContent = EXT_STRINGS.ops_pause_intro;
      box.appendChild(intro);

      const row = (label, value) => {
        const line = document.createElement("p");
        const name = document.createElement("strong");
        name.textContent = label + ": ";
        line.appendChild(name);
        line.appendChild(document.createTextNode(value || "—"));
        box.appendChild(line);
      };
      row(EXT_STRINGS.ops_pause_account, accountReference);
      row(EXT_STRINGS.ops_pause_service_line, serviceLineId);

      let onKey = null;
      const finish = (confirmed) => {
        document.removeEventListener("keydown", onKey, true);
        overlay.remove();
        resolve(confirmed);
      };
      onKey = (e) => {
        if (e.key !== "Escape") return;
        e.stopPropagation();
        finish(false);
      };

      const actionsRow = document.createElement("div");
      actionsRow.className = "slrc-modal-actions";
      const confirm = document.createElement("button");
      confirm.type = "button";
      confirm.className = "slrc-modal-btn slrc-modal-primary";
      confirm.textContent = EXT_STRINGS.ops_pause_confirm;
      // Only a person's click confirms: a page script can click a button in
      // the light DOM, and this one stops somebody's service.
      confirm.addEventListener("click", (e) => { if (e.isTrusted) finish(true); });
      const cancel = document.createElement("button");
      cancel.type = "button";
      cancel.className = "slrc-modal-btn";
      cancel.textContent = EXT_STRINGS.ops_pause_cancel;
      cancel.addEventListener("click", () => finish(false));
      actionsRow.appendChild(confirm);
      actionsRow.appendChild(cancel);
      box.appendChild(actionsRow);

      overlay.appendChild(box);
      document.addEventListener("keydown", onKey, true);
      document.body.appendChild(overlay);
      cancel.focus();
    });

  const runPauseSubscriptionFlow = async (progress = () => {}) => {
    const sl = findServiceLineId();
    if (!sl) throw new Error("لم يتم العثور على Service Line — افتح صفحة الاشتراك أولاً");

    const confirmed = await askPause({
      serviceLineId: sl,
      accountReference: OPS_ACCOUNT_CONTEXT.accountNumberFromUrl(location.href),
    });
    if (!confirmed) return { paused: false, cancelled: true };
    // The page may have moved to another line while the dialog was open.
    if (findServiceLineId() !== sl) throw new Error(EXT_STRINGS.ops_reactivate_refused_service_line_changed);
    progress("⏳ جاري الإيقاف...");

    // The sync that follows names this operation, so LEVANT explains the
    // change by it rather than logging it as nobody's.
    const correlationId = crypto.randomUUID();
    const pause = {
      operation: OPS_OPERATION_EVENTS.OPERATIONS.SERVICE_PAUSE,
      correlationId: correlationId,
      serviceLineId: sl,
    };
    let result;
    let answeredAt;
    try {
      result = await pauseSubscription(sl);
      answeredAt = new Date().toISOString();
    } catch (e) {
      await reportOperation({
        ...pause,
        occurredAt: new Date().toISOString(),
        result: OPS_OPERATION_EVENTS.RESULTS.FAILURE,
        errorCode: e.reasonCode || "network",
        details: {
          is_immediate: false,
          ...(e.httpStatus ? { http_status: e.httpStatus } : {}),
          ...(e.providerCodes && e.providerCodes.length ? { provider_error_codes: e.providerCodes } : {}),
        },
      });
      throw e;
    }

    await reportOperation({
      ...pause,
      occurredAt: answeredAt,
      result: OPS_OPERATION_EVENTS.RESULTS.SUCCESS,
      newValue: result.effectiveDate ? `إيقاف مؤقت من ${result.effectiveDate}` : "إيقاف مؤقت",
      details: {
        is_immediate: false,
        http_status: result.httpStatus,
        ...(result.effectiveAt ? { effective_at: result.effectiveAt } : {}),
      },
    });
    // Recorded first, then synced — durably, after the event, never the write
    // again: once now, and once more when a fresh read shows the stop from
    // the date Starlink answered. No date answered, no second sync is guessed.
    await rememberCorrelation(sl, correlationId);
    const effect = OPS_POST_SYNC.pauseEffect({ is_immediate: false, effective_at: result.effectiveAt });
    const sync = await requestAutoSync(sl, correlationId, { operation: pause.operation, effect: effect });
    return { paused: true, ...result, sync: sync, effect: effect };
  };

  const runPauseAction = async (ctx) => {
    ctx.status("loading", EXT_STRINGS.ops_pause_title);
    try {
      const { cancelled, effectiveDate, effectiveAt, sync, effect } = await runPauseSubscriptionFlow((text) => ctx.status("loading", text));
      if (cancelled) {
        ctx.status("idle", null);
        showToast(EXT_STRINGS.ops_pause_cancelled, true);
        return;
      }
      ctx.status("success", EXT_STRINGS.ops_pause_request_status);
      const done = OPS_SYNC_RESULT.pauseAccepted(effectiveAt);
      showToast(`${done}\n${sync.view.text}${pauseEffectNote(sync, effect, effectiveDate)}`, sync.answered ? sync.view.ok : sync.queued, true);
    } catch (e) {
      console.error("[Ops Report] pause subscription", e);
      ctx.status("error", "❌ خطأ");
      showToast(e.message || "فشل الإيقاف المؤقت", false);
    }
  };

  // ---------- Reactivation ----------
  //
  // Two paths, both proven on 2026-09-27, one request:
  //
  //   an ENDED line, back on the plan it already has;
  //   a line the employee put into STANDBY by hand, onto a plan LEVANT sells,
  //   «from now».
  //
  // OPS_REACTIVATION decides which path a line is on, whether it may go, and
  // builds the request; this section reads, asks the employee, writes once,
  // reads back, records, and syncs. When an ended line is not offered its
  // plan, the answer is to put it into Standby in Starlink and press again —
  // entering Standby is never automated, because that write was never
  // captured.
  //
  // Never a blind retry. A write whose answer is lost, or that Starlink
  // accepted and the read-back cannot confirm, is recorded as such and the
  // employee is sent to «مزامنة LEVANT» — the button is not pressed for them
  // again, and a guard refuses a second attempt on the same line for thirty
  // minutes. Only a definite refusal from Starlink lifts it: nothing changed.
  const REACTIVATION_GUARD_KEY = "opsRecentReactivation";
  const REACTIVATION_GUARD_MS = 30 * 60 * 1000;

  const reactivationGuard = async () => {
    try {
      const bag = await chrome.storage.local.get(REACTIVATION_GUARD_KEY);
      const map = bag && bag[REACTIVATION_GUARD_KEY];
      return map && typeof map === "object" ? map : {};
    } catch {
      return {};
    }
  };

  const recentlyReactivated = async (sl) => {
    const at = (await reactivationGuard())[sl];
    return typeof at === "number" && Date.now() - at < REACTIVATION_GUARD_MS;
  };

  const setReactivationGuard = async (sl, on) => {
    try {
      const map = Object.assign({}, await reactivationGuard());
      if (on) map[sl] = Date.now();
      else delete map[sl];
      await chrome.storage.local.set({ [REACTIVATION_GUARD_KEY]: map });
    } catch {}
  };

  /*
   * The reads Starlink's own dialog makes before its confirm: the line, the
   * change options (which ARE the price — there is no separate quote), the
   * demand surcharge, and the payment method. Only the presence of a payment
   * method is used; nothing about it is shown, kept or sent.
   */
  const readReactivationState = async (sl) => {
    const [serviceLine, changeOptions, demandSurcharge] = await Promise.all([
      fetchServiceLine(sl),
      apiGet(`/api/webagg/v1/public/subscriptions/change-options/${encodeURIComponent(sl)}`),
      apiGet(`/api/webagg/v1/demand-surcharge/${encodeURIComponent(sl)}`),
    ]);
    let paymentMethod = null;
    let paymentMethodFailed = false;
    try {
      paymentMethod = await apiGet("/api/webagg/v1/payment-method");
    } catch {
      paymentMethodFailed = true;
    }
    return { serviceLine, changeOptions, demandSurcharge, paymentMethod, paymentMethodFailed, billingSuspended: await billingSuspendedFor(serviceLine) };
  };

  /*
   * Whether Starlink holds this line's ACCOUNT for an unpaid bill — the
   * account's `active-suspension-categories` naming PastDueBillingSuspension,
   * the field Starlink's own «disabled due to a billing issue» banner reads.
   * Null when it could not be read: the line's own flags still refuse a
   * suspended line, so a failed read loses the reason, never a guard.
   */
  const billingSuspendedFor = async (serviceLine) => {
    const acc = OPS_REACTIVATION.accountReferenceOf(serviceLine);
    if (!acc) return null;
    try {
      const items = OPS_PROVIDER_READS.suspensions(await apiGet(OPS_PROVIDER_READS.URLS.suspensions(acc)));
      return Array.isArray(items) ? OPS_PROVIDER_READS.billingSuspended(items) : null;
    } catch {
      return null;
    }
  };

  /*
   * LEVANT's naming of one Starlink read — the ONE package authority for
   * both writes that pick a product (a Standby reactivation and «تغيير
   * الباقة»). Asked with the same evidence as the panel, plus the line's own
   * product (`provider_plan`) and every product change-options offers
   * (`offered_plans`), each named by the server's `ProviderPlanValue`, the
   * mapping a sync writes with. No catalogue table lives in this browser: a
   * `gr-` product and a `cy-` one are whatever LEVANT says they are.
   *
   * Also passed on as they come: the package LEVANT RECORDED for the account
   * (`details.plan`, which Standby never overwrites), whether the reader may
   * see that record, and whether this line's dish IS the one it describes
   * (`device_comparison.physical_match`). The evaluators refuse each missing
   * piece by name; nothing here guesses one.
   */
  const levantPlans = async (state) => {
    const options = state && state.changeOptions && state.changeOptions.content;
    const offered = options && Array.isArray(options.changeOptions)
      ? options.changeOptions
        .map((o) => (o && o.productResponse ? o.productResponse : null))
        .filter((r) => r && typeof r.productId === "string" && r.isStandby !== true)
        // The provider's own words travel raw: LEVANT recognises an id it has
        // not seen by them — for display and comparison only, never a write
        // (0.10.8). `description` is the field read; none other is guessed at.
        .map((r) => ({
          productId: r.productId,
          productDescription: typeof r.description === "string" && r.description.trim() !== "" ? r.description : null,
        }))
      : [];
    const sub = state && state.serviceLine && state.serviceLine.content ? state.serviceLine.content.subscription : null;
    const current = sub && typeof sub.productId === "string" ? sub.productId : null;
    const logins = await OPS_PROVIDER_SNAPSHOT.collectAliasEvidence(apiGet);
    if (logins.failed) return null;
    const device = OPS_DEVICE_IDENTITY.deviceIdentity(state.serviceLine);
    const res = await ops("opsAccountContext", {
      aliasEvidence: logins.evidence,
      identity: device.ok ? device : null,
      plan: current ? { productId: current, productDescription: typeof sub.productDescription === "string" ? sub.productDescription : null } : null,
      offered: offered,
    });
    // A definite "not this account" is not "LEVANT is down": said as itself.
    if (OPS_WORKSPACE_MODEL.blocksWrites(OPS_WORKSPACE_MODEL.resolution(res))) return { unmatched: true };
    if (!res || !res.ok || !res.offeredPlans) return null;
    const details = res.account && res.account.details;
    const comparison = details && details.device_comparison;
    return {
      offered: res.offeredPlans,
      // The line's own product, as LEVANT named it — bound to the id LEVANT's
      // answer says it named (the rules compare it with the line's product),
      // and how LEVANT knows it: only a known id may be written from (0.10.8).
      currentProductId: res.providerPlan ? res.providerPlan.productId : null,
      current: res.providerPlan ? res.providerPlan.package : null,
      currentSource: res.providerPlan ? res.providerPlan.source : null,
      currentPlanId: res.providerPlan ? res.providerPlan.commercialPlanId : null,
      currentPlanName: res.providerPlan ? res.providerPlan.commercialPlanName : null,
      // Null outside the reader's website scope or the full projection: the
      // package is LEVANT's record, and an operator is not told it there.
      visible: Boolean(details && Object.prototype.hasOwnProperty.call(details, "plan")),
      sameDevice: Boolean(comparison && comparison.physical_match === true),
      stored: details && details.plan ? details.plan.package : null,
    };
  };

  const formatAmount = (price) => (price ? formatMoney(price.amount, price.currency) || "0" : "");

  /*
   * The confirmation, for both paths. Never one click: the confirm button
   * stays disabled until the employee ticks that they read the amounts. An
   * ended line comes back on its own plan; a Standby line on the package
   * LEVANT recorded (0.10.6), shown as before and after — LEVANT's package
   * and the Starlink product for it. Nothing is chosen here: a choice was how
   * a 100 GB line could come back Unlimited. Every figure is for that plan:
   * monthly and from when, what is due now, each charge, each credit, the
   * demand surcharge — and that it takes effect now. Built from DOM nodes
   * and textContent; nothing here is HTML.
   *
   * `changed` is set when the figures moved after the employee confirmed:
   * the dialog says so, shows what was due before, and offers only the fresh
   * figures for the plan already chosen. It is a NEW dialog — the
   * acknowledgement starts unticked, so nothing from the old one carries over.
   *
   * Resolves the chosen plan, or null.
   */
  const askReactivation = ({ facts, choices, fromStandby, changed, storedPackage }) =>
    new Promise((resolve) => {
      const overlay = document.createElement("div");
      overlay.id = "slrc-modal";
      overlay.setAttribute("role", "dialog");
      overlay.setAttribute("aria-modal", "true");

      const box = document.createElement("div");
      box.className = "slrc-modal-box";

      const title = document.createElement("h3");
      title.textContent = EXT_STRINGS.ops_reactivate_title;
      box.appendChild(title);

      const intro = document.createElement("p");
      intro.textContent = fromStandby ? EXT_STRINGS.ops_reactivate_intro_standby : EXT_STRINGS.ops_reactivate_intro;
      box.appendChild(intro);

      if (changed) {
        const moved = document.createElement("p");
        moved.className = "slrc-modal-warning";
        moved.textContent = EXT_STRINGS.ops_reactivate_price_changed;
        box.appendChild(moved);
      }

      const row = (parent, label, value) => {
        const line = document.createElement("p");
        const name = document.createElement("strong");
        name.textContent = label + ": ";
        line.appendChild(name);
        line.appendChild(document.createTextNode(value || EXT_STRINGS.ops_reactivate_unknown));
        parent.appendChild(line);
      };
      row(box, EXT_STRINGS.ops_reactivate_account, facts.accountReference);
      row(box, EXT_STRINGS.ops_reactivate_service_line, facts.serviceLineId);
      row(box, EXT_STRINGS.ops_reactivate_serial, facts.serial);
      if (fromStandby) {
        row(box, EXT_STRINGS.ops_reactivate_current_state, EXT_STRINGS.ops_reactivate_standby_state);
        // What it was, what it becomes: LEVANT's package, and Starlink's product for it.
        row(box, EXT_STRINGS.ops_reactivate_package_before, EXT_STRINGS["overlay_package_" + storedPackage]);
      } else {
        row(box, EXT_STRINGS.ops_reactivate_ended, choices[0].endedOn);
      }

      // One choice on both paths: an ended line's own plan, a Standby line's
      // LEVANT package. Nothing is picked in this dialog.
      const selected = choices[0];
      if (fromStandby) {
        row(box, EXT_STRINGS.ops_reactivate_target_package, `${EXT_STRINGS["overlay_package_" + selected.package]} — ${selected.planName}`);
      } else {
        row(box, EXT_STRINGS.ops_reactivate_plan, selected.planName);
      }
      if (changed) row(box, EXT_STRINGS.ops_reactivate_previous_due, formatAmount(changed.previous.dueNow));

      const pricing = document.createElement("div");
      box.appendChild(pricing);

      const ack = document.createElement("label");
      ack.className = "slrc-modal-ack";
      const tick = document.createElement("input");
      tick.type = "checkbox";
      ack.appendChild(tick);
      ack.appendChild(document.createTextNode(EXT_STRINGS.ops_reactivate_ack));
      box.appendChild(ack);

      const confirm = document.createElement("button");
      const render = () => {
        pricing.replaceChildren();
        confirm.disabled = !tick.checked;
        const due = selected.dueNow;
        row(pricing, EXT_STRINGS.ops_reactivate_recurring, formatAmount(selected.recurring));
        row(pricing, EXT_STRINGS.ops_reactivate_effective, selected.recurring.effectiveDate);
        row(pricing, EXT_STRINGS.ops_reactivate_due_now, formatAmount(due));
        due.charges.forEach((value) => row(pricing, EXT_STRINGS.ops_reactivate_charge_line, formatMoney(value, due.currency)));
        due.credits.forEach((value) => row(pricing, EXT_STRINGS.ops_reactivate_credit_line, formatMoney(value, due.currency)));
        row(
          pricing,
          EXT_STRINGS.ops_reactivate_surcharge,
          selected.surcharge.amount > 0 ? formatAmount(selected.surcharge) : EXT_STRINGS.ops_reactivate_none,
        );
        const now = document.createElement("p");
        now.textContent = EXT_STRINGS.ops_reactivate_effective_now;
        pricing.appendChild(now);
        if (due.amount > 0) {
          const warning = document.createElement("p");
          warning.className = "slrc-modal-warning";
          warning.textContent = OPS_SYNC_RESULT.fill(EXT_STRINGS.ops_reactivate_immediate_warning, { amount: formatAmount(due) });
          pricing.appendChild(warning);
        }
      };

      let onKey = null;
      const finish = (choice) => {
        document.removeEventListener("keydown", onKey, true);
        overlay.remove();
        resolve(choice);
      };
      onKey = (e) => {
        if (e.key !== "Escape") return;
        e.stopPropagation();
        finish(null);
      };

      const actions = document.createElement("div");
      actions.className = "slrc-modal-actions";
      confirm.type = "button";
      confirm.className = "slrc-modal-btn slrc-modal-primary";
      confirm.textContent = EXT_STRINGS.ops_reactivate_confirm;
      confirm.disabled = true;
      confirm.addEventListener("click", (e) => { if (e.isTrusted && tick.checked) finish(selected); });
      tick.addEventListener("change", render);
      const cancel = document.createElement("button");
      cancel.type = "button";
      cancel.className = "slrc-modal-btn";
      cancel.textContent = EXT_STRINGS.ops_reactivate_cancel;
      cancel.addEventListener("click", () => finish(null));
      actions.appendChild(confirm);
      actions.appendChild(cancel);
      box.appendChild(actions);

      render();
      overlay.appendChild(box);
      document.addEventListener("keydown", onKey, true);
      document.body.appendChild(overlay);
      cancel.focus();
    });

  /** The one provider write, sent once. `reached: false` means nobody knows. */
  const sendReactivation = async (request) => {
    let res;
    try {
      res = await fetch(request.path, {
        method: "POST",
        credentials: "include",
        headers: { "Content-Type": "application/json", Accept: "application/json" },
        body: request.body,
      });
    } catch {
      return { reached: false, status: null, json: null };
    }
    let json = null;
    try {
      const text = await res.text();
      json = text ? JSON.parse(text) : null;
    } catch {
      json = null;
    }
    return { reached: true, status: res.status, json };
  };

  /** Read the line back until it proves the reactivation, a few times at most. Reads only. */
  const verifyReactivation = async (sl, reference, productId, fromStandby) => {
    let last = { verified: false, reason: "unreadable" };
    for (const wait of [1500, 3000, 5000]) {
      await new Promise((r) => setTimeout(r, wait));
      try {
        last = OPS_REACTIVATION.verify(await fetchServiceLine(sl), reference, productId, { fromStandby: fromStandby });
      } catch {
        last = { verified: false, reason: "unreadable" };
      }
      if (last.verified) return last;
    }
    return last;
  };

  /*
   * The adapter between OPS_REACTIVATION_FLOW and this page. The flow owns the
   * order — including the fresh read and the comparison after Confirm that
   * nothing may skip — and this supplies the effects. The service line is
   * pinned once, here: every read and the write use it, never whatever the
   * page shows by then.
   */
  const runReactivationFlow = async (progress) => {
    const sl = findServiceLineId();
    const outcome = await OPS_REACTIVATION_FLOW.run({
      serviceLineId: sl,
      currentServiceLineId: findServiceLineId,
      recentlyReactivated: () => recentlyReactivated(sl),
      setGuard: (on) => setReactivationGuard(sl, on),
      readState: () => readReactivationState(sl),
      levantPackages: levantPlans,
      now: () => Date.now(),
      confirm: ({ state, choices, fromStandby, changed, storedPackage }) => {
        const identity = OPS_DEVICE_IDENTITY.deviceIdentity(state.serviceLine);
        const facts = {
          serviceLineId: sl,
          accountReference: identity.ok ? identity.accountReferenceId : OPS_ACCOUNT_CONTEXT.accountNumberFromUrl(location.href),
          serial: identity.ok ? identity.dishSerialNumber : null,
        };
        return askReactivation({ facts: facts, choices: choices, fromStandby: fromStandby, changed: changed, storedPackage: storedPackage });
      },
      recordContext: async (state) => {
        const identity = OPS_DEVICE_IDENTITY.deviceIdentity(state.serviceLine);
        return {
          aliasEvidence: (await OPS_PROVIDER_SNAPSHOT.collectAliasEvidence(apiGet)).evidence,
          device: identity.ok ? identity : null,
          serviceLineId: sl,
          accountReference: identity.ok ? identity.accountReferenceId : OPS_ACCOUNT_CONTEXT.accountNumberFromUrl(location.href),
        };
      },
      send: sendReactivation,
      verify: (reference, productId, fromStandby) => verifyReactivation(sl, reference, productId, fromStandby),
      report: reportOperation,
      rememberCorrelation: (correlationId) => rememberCorrelation(sl, correlationId),
      // Durable: a sync that cannot run now is kept and retried, never the write.
      sync: (correlationId) => requestAutoSync(sl, correlationId, { operation: "service_reactivate" }),
      // Not shown yet: no sync of the line as it is — only once a read proves it.
      followUp: (correlationId, proof) =>
        requestAutoSync(sl, correlationId, { operation: "service_reactivate", syncNow: false, effect: { kind: "reactivated", proof: proof } }),
      newId: () => crypto.randomUUID(),
      progress: progress,
    });

    const message = OPS_REACTIVATION_FLOW.failureMessage(outcome);
    if (message) {
      const err = new Error(message);
      err.reason = (outcome.reasons || [outcome.state]).join(",");
      throw err;
    }
    return outcome;
  };

  const runReactivationAction = async (ctx) => {
    ctx.status("loading", EXT_STRINGS.ops_reactivate_reading);
    try {
      const outcome = await runReactivationFlow((text) => ctx.status("loading", text));
      if (outcome.state === "cancelled") {
        ctx.status("idle", null);
        showToast(EXT_STRINGS.ops_reactivate_cancelled, true);
      } else if (outcome.state === "verified") {
        // Starlink HAS reactivated, whatever LEVANT answers next.
        ctx.status("success", EXT_STRINGS.ops_reactivate_done);
        if (outcome.sync.answered) {
          showToast(`${EXT_STRINGS.ops_reactivate_success}\n${outcome.sync.view.text}`, outcome.sync.view.ok, true);
        } else if (outcome.sync.queued) {
          // Kept and retried by itself — nothing for the employee to press.
          showToast(EXT_STRINGS.ops_reactivate_sync_queued, true, true);
        } else {
          showToast(OPS_SYNC_RESULT.fill(EXT_STRINGS.ops_reactivate_sync_failed, { reason: outcome.sync.view.text }), false);
        }
      } else if (outcome.state === "unverified" || outcome.state === "uncertain") {
        // Accepted, or unknown: the extension keeps reading Starlink and syncs
        // LEVANT itself once the line shows it — the write is never re-sent.
        ctx.status("success", EXT_STRINGS.ops_reactivate_pending_proof);
        if (outcome.followUp && outcome.followUp.answered) {
          showToast(`${EXT_STRINGS.ops_reactivate_success}\n${outcome.followUp.view.text}`, outcome.followUp.view.ok, true);
        } else {
          showToast(outcome.state === "unverified" ? EXT_STRINGS.ops_reactivate_unverified : EXT_STRINGS.ops_reactivate_uncertain, true, true);
        }
      } else {
        ctx.status("error", EXT_STRINGS.ops_reactivate_not_done);
        showToast({
          mfa: EXT_STRINGS.ops_reactivate_mfa,
          refused: EXT_STRINGS.ops_reactivate_refused,
        }[outcome.state] || EXT_STRINGS.ops_generic_failure, false);
      }
    } catch (e) {
      console.error("[Ops] reactivation", e && e.reason);
      ctx.status("error", EXT_STRINGS.ops_reactivate_not_done);
      showToast(e.message || EXT_STRINGS.ops_generic_failure, false);
    }
  };

  // ---------- «تغيير الباقة» ----------
  //
  // An approved LEVANT request, carried out on Starlink: 100 GB ↔ the open
  // package, «from now», through the request captured on 2026-10-03 — the
  // same one reactivation sends. OPS_PLAN_CHANGE decides and
  // OPS_PLAN_CHANGE_FLOW sequences (LEVANT's request before the first read
  // and again before the write, the re-read after Confirm, one write, the
  // read-back); this section supplies the reads, the dialog and the write.
  //
  // The write needs LEVANT's claim (0.10.5): under the request's row lock and
  // a unique slot, ONE execution per request, across tabs, browsers,
  // machines and Operators — and an unknown result holds the request for good.
  // The thirty-minute key below is only this browser's quick "you just did
  // this" answer: read then written, it could never stop another tab, and it
  // decides nothing. The Intake request is never completed from here — its
  // Operator finishes it.
  const PLAN_CHANGE_GUARD_KEY = "opsRecentPlanChange";
  const PLAN_CHANGE_GUARD_MS = 30 * 60 * 1000;

  const planChangeGuard = async () => {
    try {
      const bag = await chrome.storage.local.get(PLAN_CHANGE_GUARD_KEY);
      const map = bag && bag[PLAN_CHANGE_GUARD_KEY];
      return map && typeof map === "object" ? map : {};
    } catch {
      return {};
    }
  };

  const recentlyChangedPlan = async (sl) => {
    const at = (await planChangeGuard())[sl];
    return typeof at === "number" && Date.now() - at < PLAN_CHANGE_GUARD_MS;
  };

  const setPlanChangeGuard = async (sl, on) => {
    try {
      const map = Object.assign({}, await planChangeGuard());
      if (on) map[sl] = Date.now();
      else delete map[sl];
      await chrome.storage.local.set({ [PLAN_CHANGE_GUARD_KEY]: map });
    } catch (e) {
      // Said, not swallowed — and nothing depends on it: LEVANT's claim holds.
      console.warn("[Ops] plan-change quick guard not stored", e && e.name);
    }
  };

  /*
   * LEVANT's grant for the ONE write: the request the employee confirmed
   * (reference, revision, pair) and the evidence of the account this pinned
   * line is on — the logins and the line's own device, resolved by LEVANT as
   * account-context resolves them. A login read that failed asks nothing.
   */
  const claimPlanChange = async (sl, request, products) => {
    const logins = await OPS_PROVIDER_SNAPSHOT.collectAliasEvidence(apiGet);
    if (logins.failed) return { state: "unavailable" };
    let identity = null;
    try {
      const device = OPS_DEVICE_IDENTITY.deviceIdentity(await fetchServiceLine(sl));
      identity = device.ok ? device : null;
    } catch {}
    const res = await ops("opsPlanChangeClaim", { aliasEvidence: logins.evidence, identity: identity, serviceLineId: sl, request: request, products: products });
    if (res && res.ok && res.execution) return { state: "granted", execution: res.execution };
    if (res && (res.error === "plan_change_execution_exists" || res.error === "plan_change_not_claimable" || res.error === "provider_product_not_trusted")) {
      return { state: "refused", reason: res.error, hold: res.hold || null };
    }
    return { state: "unavailable" };
  };

  /** What Starlink answered, to LEVANT's execution record. A failure is said, never retried into a write. */
  const reportPlanChangeResult = async (execution, outcome, details) => {
    const res = await ops("opsPlanChangeResult", { executionId: execution.id, outcome: outcome, details: details || null });
    if (!res || !res.ok) console.warn("[Ops] plan-change result not recorded", outcome, res && res.error);
    return res;
  };

  /** The two reads Starlink's own picker makes: the line, and its change options (which ARE the price). */
  const readPlanChangeState = async (sl) => {
    const [serviceLine, changeOptions] = await Promise.all([
      fetchServiceLine(sl),
      apiGet(`/api/webagg/v1/public/subscriptions/change-options/${encodeURIComponent(sl)}`),
    ]);
    const captured = OPS_PROVIDER_READS.catalogProducts(changeOptions);
    if (Array.isArray(captured) && captured.length > 0) {
      // A catalog capture is a read-only side effect. It never gates the
      // employee's immediate plan-change flow and sends no line/account data.
      void ops("opsProviderProductsCapture", { products: captured }).then((result) => {
        if (!result || !result.ok) console.warn("[Ops] provider product catalog capture was not saved");
      });
    }
    // A Priority line's pool (0.17.0): the same GET the sync makes, only for
    // a line that names one. Read, never trusted past the rules that use it.
    const sub = serviceLine && serviceLine.content && serviceLine.content.subscription;
    const poolId = sub && typeof sub.dataPoolId === "string" && OPS_PROVIDER_SNAPSHOT.DATA_POOL_ID.test(sub.dataPoolId) ? sub.dataPoolId : null;
    const dataPool = poolId ? await apiGet(OPS_PROVIDER_SNAPSHOT.DATA_POOL_URL(poolId)) : null;
    return { serviceLine: { ...serviceLine, service_line_id: sl }, changeOptions, dataPool, serviceLineId: sl, observedAt: new Date().toISOString() };
  };

  /*
   * LEVANT's approved «تغيير الباقة» for the account on this line, asked
   * FRESH: the logins and the pinned line's device, the resolver a billing
   * reservation uses, and the request LEVANT returns only when its Operator
   * could act on it now. Anything short of that is a no — LEVANT
   * unreachable included.
   */
  const planChangeRequest = async (sl) => {
    const res = await resolveLevantAccount(sl);
    if (OPS_WORKSPACE_MODEL.blocksWrites(res)) return { state: "unmatched" };
    if (res.state !== OPS_WORKSPACE_MODEL.STATE.MATCHED) return { state: "unavailable" };
    if (!res.account.details) return { state: "outside_scope" };
    const open = res.account.details.open_plan_change;
    return OPS_PLAN_CHANGE.requestPair(open) || OPS_DATA_BLOCK_CHANGE.requestOf(open)
      ? { state: "ok", request: open, accountNumber: res.account.account_number }
      : { state: "none" };
  };

  const packageLabel = (pkg) => EXT_STRINGS["overlay_package_" + pkg] || pkg;

  /*
   * The confirmation: what the employee is about to change, and what it
   * costs — the request, the device, both plans in LEVANT's words with
   * Starlink's own names, the new monthly price, what is due now (each charge
   * and credit when there is more than one line), and that it applies now.
   * Cancel has the focus and Escape cancels; only a person's click confirms.
   * `changed` says the figures moved after a confirmation: the old amount is
   * shown beside the new ones and nothing carries over. Built from DOM nodes
   * and textContent. Resolves true only on Confirm.
   */
  const askPlanChange = ({ facts, plan, changed }) =>
    new Promise((resolve) => {
      const overlay = document.createElement("div");
      overlay.id = "slrc-modal";
      overlay.setAttribute("role", "dialog");
      overlay.setAttribute("aria-modal", "true");
      overlay.setAttribute("aria-label", EXT_STRINGS.ops_plan_change_title);

      const box = document.createElement("div");
      box.className = "slrc-modal-box";
      const title = document.createElement("h3");
      title.textContent = EXT_STRINGS.ops_plan_change_title;
      box.appendChild(title);

      if (changed) {
        const moved = document.createElement("p");
        moved.className = "slrc-modal-warning";
        moved.textContent = EXT_STRINGS.ops_plan_change_price_changed;
        box.appendChild(moved);
      }

      const row = (label, value) => {
        const line = document.createElement("p");
        const name = document.createElement("strong");
        name.textContent = label + ": ";
        line.appendChild(name);
        line.appendChild(document.createTextNode(value || EXT_STRINGS.ops_reactivate_unknown));
        box.appendChild(line);
      };
      const named = (pkg, starlinkName) => (starlinkName ? `${packageLabel(pkg)} (⁦${starlinkName}⁩)` : packageLabel(pkg));
      const due = plan.dueNow;
      row(EXT_STRINGS.ops_plan_change_request, facts.reference);
      row(EXT_STRINGS.ops_plan_change_device, facts.device);
      row(EXT_STRINGS.ops_plan_change_current, named(plan.currentCommercialName || plan.currentPackage, plan.currentName));
      row(EXT_STRINGS.ops_plan_change_target, named(plan.targetCommercialName || plan.targetPackage, plan.targetName));
      row(EXT_STRINGS.ops_plan_change_when, plan.timing === 'next_cycle' ? EXT_STRINGS.ops_plan_change_when_next_cycle : EXT_STRINGS.ops_plan_change_when_now);
      if (plan.effectiveTimestamp) row(EXT_STRINGS.ops_plan_change_effective_date, new Date(plan.effectiveTimestamp).toLocaleString());
      row(EXT_STRINGS.ops_plan_change_monthly, formatAmount(plan.recurring));
      row(EXT_STRINGS.ops_plan_change_due_now, formatAmount(due));
      if (due.charges.length + due.credits.length > 1) {
        due.charges.forEach((value) => row(EXT_STRINGS.ops_plan_change_charge_line, formatMoney(value, due.currency)));
        due.credits.forEach((value) => row(EXT_STRINGS.ops_plan_change_credit_line, formatMoney(value, due.currency)));
      }
      if (changed) row(EXT_STRINGS.ops_plan_change_previous_due, formatAmount(changed.previous.dueNow));

      let onKey = null;
      const finish = (confirmed) => {
        document.removeEventListener("keydown", onKey, true);
        overlay.remove();
        resolve(confirmed);
      };
      onKey = (e) => {
        if (e.key !== "Escape") return;
        e.stopPropagation();
        finish(false);
      };

      const actionsRow = document.createElement("div");
      actionsRow.className = "slrc-modal-actions";
      const confirm = document.createElement("button");
      confirm.type = "button";
      confirm.className = "slrc-modal-btn slrc-modal-primary";
      confirm.textContent = EXT_STRINGS.ops_plan_change_confirm;
      // Only a person's click confirms: the dialog is in the page's DOM, and
      // this changes a customer's service and bill.
      confirm.addEventListener("click", (e) => { if (e.isTrusted) finish(true); });
      const cancel = document.createElement("button");
      cancel.type = "button";
      cancel.className = "slrc-modal-btn";
      cancel.textContent = EXT_STRINGS.ops_plan_change_cancel;
      cancel.addEventListener("click", () => finish(false));
      actionsRow.appendChild(confirm);
      actionsRow.appendChild(cancel);
      box.appendChild(actionsRow);

      overlay.appendChild(box);
      document.addEventListener("keydown", onKey, true);
      document.body.appendChild(overlay);
      cancel.focus();
    });

  /*
   * The confirmation of a Priority change (0.17.0): the request, the device,
   * LEVANT's two names, the blocks in Starlink's own byte counts, when it
   * applies, and Starlink's own price lines exactly as it states them — one
   * block's price per line, never a total this extension computed. Cancel has
   * the focus and Escape cancels; only a person's click confirms.
   */
  const askDataBlockChange = ({ facts, plan, request, changed }) =>
    new Promise((resolve) => {
      const overlay = document.createElement("div");
      overlay.id = "slrc-modal";
      overlay.setAttribute("role", "dialog");
      overlay.setAttribute("aria-modal", "true");
      overlay.setAttribute("aria-label", EXT_STRINGS.ops_data_block_title);
      const box = document.createElement("div");
      box.className = "slrc-modal-box";
      const title = document.createElement("h3");
      title.textContent = EXT_STRINGS.ops_data_block_title;
      box.appendChild(title);
      if (changed) {
        const moved = document.createElement("p");
        moved.className = "slrc-modal-warning";
        moved.textContent = EXT_STRINGS.ops_plan_change_price_changed;
        box.appendChild(moved);
      }
      const row = (label, value) => {
        const line = document.createElement("p");
        const name = document.createElement("strong");
        name.textContent = label + ": ";
        line.appendChild(name);
        line.appendChild(document.createTextNode(value || EXT_STRINGS.ops_reactivate_unknown));
        box.appendChild(line);
      };
      const gb = (bytes) => (Number.isFinite(bytes) && bytes > 0 ? `${Math.round(bytes / 1e7) / 100} GB` : "?");
      row(EXT_STRINGS.ops_plan_change_request, facts.reference);
      row(EXT_STRINGS.ops_plan_change_device, facts.device);
      row(EXT_STRINGS.ops_plan_change_current, request.current_plan_name);
      row(EXT_STRINGS.ops_plan_change_target, request.target_plan_name);
      row(EXT_STRINGS.ops_data_block_blocks, plan.blocks.filter((b) => b.count > 0).map((b) => `${b.count} × ⁦${gb(b.bytes)}⁩`).join(" + "));
      row(EXT_STRINGS.ops_plan_change_when, plan.timing === "next_cycle" ? EXT_STRINGS.ops_plan_change_when_next_cycle : EXT_STRINGS.ops_plan_change_when_now);
      if (plan.effectiveTimestamp) row(EXT_STRINGS.ops_plan_change_effective_date, new Date(plan.effectiveTimestamp).toLocaleString());
      (plan.immediateCharges || []).forEach((c) => row(EXT_STRINGS.ops_data_block_charge_now, `${formatMoney(c.amount, c.currency)} (⁦${c.productId}⁩)`));
      (plan.recurringCharges || []).forEach((c) => row(EXT_STRINGS.ops_data_block_charge_monthly, `${formatMoney(c.amount, c.currency)} (⁦${c.productId}⁩)`));
      const note = document.createElement("p");
      note.className = "slrc-modal-warning";
      note.textContent = EXT_STRINGS.ops_data_block_unproven;
      box.appendChild(note);

      let onKey = null;
      const finish = (confirmed) => {
        document.removeEventListener("keydown", onKey, true);
        overlay.remove();
        resolve(confirmed);
      };
      onKey = (e) => {
        if (e.key !== "Escape") return;
        e.stopPropagation();
        finish(false);
      };
      const actionsRow = document.createElement("div");
      actionsRow.className = "slrc-modal-actions";
      const confirm = document.createElement("button");
      confirm.type = "button";
      confirm.className = "slrc-modal-btn slrc-modal-primary";
      confirm.textContent = EXT_STRINGS.ops_plan_change_confirm;
      confirm.addEventListener("click", (e) => { if (e.isTrusted) finish(true); });
      const cancel = document.createElement("button");
      cancel.type = "button";
      cancel.className = "slrc-modal-btn";
      cancel.textContent = EXT_STRINGS.ops_plan_change_cancel;
      cancel.addEventListener("click", () => finish(false));
      actionsRow.appendChild(confirm);
      actionsRow.appendChild(cancel);
      box.appendChild(actionsRow);
      overlay.appendChild(box);
      document.addEventListener("keydown", onKey, true);
      document.body.appendChild(overlay);
      cancel.focus();
    });

  /** Read the line and its pool back until they prove the change, or say it is only scheduled. Reads only. */
  const verifyDataBlockChange = async (sl, plan) => {
    let last = { verified: false, reason: "unreadable" };
    for (const wait of [1500, 3000, 5000]) {
      await new Promise((r) => setTimeout(r, wait));
      try {
        last = OPS_DATA_BLOCK_CHANGE.verify(plan, await readPlanChangeState(sl));
      } catch {
        last = { verified: false, reason: "unreadable" };
      }
      if (last.verified) return last;
    }
    return last;
  };

  /** Read the line AND its change options back until both show the target. Reads only. */
  const verifyPlanChange = async (sl, reference, productId, timing = 'immediate') => {
    let last = { verified: false, reason: "unreadable" };
    for (const wait of [1500, 3000, 5000]) {
      await new Promise((r) => setTimeout(r, wait));
      try {
        const state = await readPlanChangeState(sl);
        last = OPS_PLAN_CHANGE.verify(state.serviceLine, state.changeOptions, reference, productId, timing, sl);
      } catch {
        last = { verified: false, reason: "unreadable" };
      }
      if (last.verified) return last;
    }
    return last;
  };

  /*
   * The adapter between OPS_PLAN_CHANGE_FLOW and this page. The service line
   * is pinned once, here: every read, LEVANT's question and the write use it,
   * never whatever the page shows by then.
   */
  const runPlanChangeFlow = async (progress) => {
    const sl = findServiceLineId();
    let reference = null;
    let openRequest = null;
    const outcome = await OPS_PLAN_CHANGE_FLOW.run({
      serviceLineId: sl,
      currentServiceLineId: findServiceLineId,
      recentlyChanged: () => recentlyChangedPlan(sl),
      setGuard: (on) => setPlanChangeGuard(sl, on),
      levantRequest: async () => {
        const gate = await planChangeRequest(sl);
        if (gate.state === "ok") {
          reference = gate.request.reference;
          openRequest = gate.request;
        }
        return gate;
      },
      readState: () => readPlanChangeState(sl),
      levantPlans: levantPlans,
      claim: (request, products) => claimPlanChange(sl, request, products),
      result: reportPlanChangeResult,
      now: () => Date.now(),
      // A Priority plan carries its kind; it has its own confirmation.
      confirm: ({ plan, accountNumber, changed }) => (plan.kind
        ? askDataBlockChange({ facts: { reference: reference, device: accountNumber }, plan: plan, request: openRequest, changed: changed })
        : askPlanChange({ facts: { reference: reference, device: accountNumber }, plan: plan, changed: changed })),
      recordContext: async (state) => {
        const identity = OPS_DEVICE_IDENTITY.deviceIdentity(state.serviceLine);
        return {
          aliasEvidence: (await OPS_PROVIDER_SNAPSHOT.collectAliasEvidence(apiGet)).evidence,
          device: identity.ok ? identity : null,
          serviceLineId: sl,
          accountReference: identity.ok ? identity.accountReferenceId : OPS_ACCOUNT_CONTEXT.accountNumberFromUrl(location.href),
        };
      },
      send: sendReactivation,
      verify: (ref, productId, timing) => verifyPlanChange(sl, ref, productId, timing),
      verifyDataBlocks: (plan) => verifyDataBlockChange(sl, plan),
      report: reportOperation,
      rememberCorrelation: (correlationId) => rememberCorrelation(sl, correlationId),
      // The sync that writes LEVANT's new 65/130 — durable, never the write again.
      sync: (correlationId) => requestAutoSync(sl, correlationId, { operation: "service_plan_change" }),
      followUp: (correlationId, proof) =>
        requestAutoSync(sl, correlationId, { operation: "service_plan_change", syncNow: false, effect: { kind: "plan_changed", proof: proof } }),
      progress: progress,
    });

    const message = OPS_PLAN_CHANGE_FLOW.failureMessage(outcome);
    if (message) {
      const err = new Error(message);
      err.reason = (outcome.reasons || [outcome.hold || outcome.why || outcome.reason || outcome.state]).join(",");
      throw err;
    }
    return outcome;
  };

  const runPlanChangeAction = async (ctx) => {
    ctx.status("loading", EXT_STRINGS.ops_plan_change_reading);
    try {
      const outcome = await runPlanChangeFlow((text) => ctx.status("loading", text));
      // The write went out and LEVANT could not be told: the request stays
      // held there, so nothing will send it again — but somebody should know.
      const unrecorded = outcome.resultRecorded === false ? `\n${EXT_STRINGS.ops_plan_change_result_unrecorded}` : "";
      if (outcome.state === "cancelled") {
        ctx.status("idle", null);
        showToast(EXT_STRINGS.ops_plan_change_cancelled, true);
      } else if (outcome.state === "verified") {
        // Starlink HAS changed the plan, whatever LEVANT answers next.
        ctx.status("success", EXT_STRINGS.ops_plan_change_done);
        if (outcome.sync.answered) {
          showToast(`${EXT_STRINGS.ops_plan_change_success}\n${outcome.sync.view.text}${unrecorded}`, outcome.sync.view.ok, true);
        } else if (outcome.sync.queued) {
          showToast(EXT_STRINGS.ops_plan_change_sync_queued + unrecorded, true, true);
        } else {
          showToast(OPS_SYNC_RESULT.fill(EXT_STRINGS.ops_plan_change_sync_failed, { reason: outcome.sync.view.text }) + unrecorded, false);
        }
      } else if (outcome.state === "scheduled") {
        // Starlink accepted it for the next cycle (a monthly block change
        // always is): LEVANT holds the request until a sync shows it applied.
        // This branch sat in the reactivation action, which never schedules,
        // so a scheduled plan change was shown as «not done» (0.17.0).
        ctx.status("success", EXT_STRINGS.ops_plan_change_scheduled);
        showToast(EXT_STRINGS.ops_plan_change_scheduled + unrecorded, true, true);
      } else if (outcome.state === "unverified" || outcome.state === "uncertain") {
        ctx.status("success", EXT_STRINGS.ops_plan_change_pending_proof);
        if (outcome.followUp && outcome.followUp.answered) {
          showToast(`${EXT_STRINGS.ops_plan_change_success}\n${outcome.followUp.view.text}${unrecorded}`, outcome.followUp.view.ok, true);
        } else {
          showToast((outcome.state === "unverified" ? EXT_STRINGS.ops_plan_change_unverified : EXT_STRINGS.ops_plan_change_uncertain) + unrecorded, true, true);
        }
      } else {
        ctx.status("error", EXT_STRINGS.ops_plan_change_not_done);
        showToast(({
          mfa: EXT_STRINGS.ops_plan_change_mfa,
          refused: EXT_STRINGS.ops_plan_change_refused,
        }[outcome.state] || EXT_STRINGS.ops_generic_failure) + unrecorded, false);
      }
    } catch (e) {
      console.error("[Ops] plan change", e && e.reason);
      ctx.status("error", EXT_STRINGS.ops_plan_change_not_done);
      showToast(e.message || EXT_STRINGS.ops_generic_failure, false);
    }
  };

  // ---------- Do-All Button ----------
  // ---------- Report delivery ----------
  //
  // The credential is gone from this file, which is the whole point.
  //
  // This used to hold a real Telegram bot token as a literal and POST straight
  // straight to Telegram. That file ships unpacked to every employee, so anyone
  // who opened the folder could post to the group as the bot — an accepted
  // temporary exposure with exactly this as the fix (the rule since:
  // .claude/rules/chrome-extension.md, "No secrets in a sideloaded client").
  //
  // Now: the report goes to LEVANT over the paired bearer token, and LEVANT
  // holds the bot credential. The chat and the thread are server configuration
  // and are not parameters — a client able to name a destination could post
  // company operations into any chat the bot can reach.
  //
  // Sending stays USER-INITIATED ONLY. Nothing here runs on mount, on
  // navigation or on a timer.
  const sendReport = async (text) => {
    /*
     * The DEVICE, not the provider's account reference.
     *
     * LEVANT authorises the account a report names, so this value is
     * authorization input. It used to be the provider's ACC — first the login's
     * FIRST account, then the pinned one — and both were wrong for the same
     * underlying reason: a transferred device gets a new ACC while its dish
     * does not, so an account that had moved answered "no matching account"
     * for a device sitting in front of the operator.
     *
     * Optional, as it always was: a report may name no account. Swallowing the
     * refusal keeps that true — the report still goes, unattributed, rather
     * than a whole Execute All failing on its last leg.
     */
    let identity = null;
    try {
      identity = await fetchDeviceIdentity();
    } catch {}

    const res = await ops("opsSendReport", {
      message: text,
      identity: identity,
    });
    if (!res || !res.ok) {
      throw new Error((res && res.message) || "تعذّر إرسال التقرير");
    }
  };

  // ---------- LEVANT sync ----------
  //
  // Reads Starlink and sends LEVANT the raw snapshot. There is no provider
  // write anywhere on this path: `OPS_PROVIDER_SNAPSHOT.collect` is handed a
  // GET function and the service-line reader and nothing else, and the only
  // other call is the worker's `opsProviderSync`. That is what makes
  // «مزامنة LEVANT» a safe retry after a run whose Starlink operations landed.
  const SYNC_PENDING_KEY = "opsPendingProviderSync";

  const readSyncPending = async () => {
    try {
      const bag = await chrome.storage.local.get(SYNC_PENDING_KEY);
      return (bag && bag[SYNC_PENDING_KEY]) || null;
    } catch {
      return null;
    }
  };

  const writeSyncPending = async (record) => {
    try {
      await chrome.storage.local.set({ [SYNC_PENDING_KEY]: record });
    } catch {}
  };

  const clearSyncPending = async () => {
    try {
      await chrome.storage.local.remove(SYNC_PENDING_KEY);
    } catch {}
  };

  /*
   * The last operation made on a line, for the sync that follows it.
   *
   * A reactivation's own fresh sync carries its correlation. When that sync
   * fails, or Starlink accepted and the read-back could not confirm, the
   * employee is told to press «مزامنة LEVANT» — and that later sync must say
   * which operation it follows, or LEVANT logs the employee's own
   * reactivation as a change nobody made. Kept per service line, for less
   * than the server's one-day correlation window, and only as an id.
   */
  const RECENT_CORRELATION_KEY = "opsRecentCorrelation";
  const RECENT_CORRELATION_MS = 23 * 60 * 60 * 1000;

  const rememberCorrelation = async (sl, correlationId) => {
    try {
      const bag = await chrome.storage.local.get(RECENT_CORRELATION_KEY);
      const map = Object.assign({}, bag && bag[RECENT_CORRELATION_KEY]);
      map[sl] = { id: correlationId, at: Date.now() };
      await chrome.storage.local.set({ [RECENT_CORRELATION_KEY]: map });
    } catch {}
  };

  const recentCorrelation = async (sl) => {
    try {
      const bag = await chrome.storage.local.get(RECENT_CORRELATION_KEY);
      const entry = bag && bag[RECENT_CORRELATION_KEY] && bag[RECENT_CORRELATION_KEY][sl];
      return entry && typeof entry.id === "string" && Date.now() - entry.at < RECENT_CORRELATION_MS ? entry.id : null;
    } catch {
      return null;
    }
  };

  /*
   * One sync.
   *
   * The standalone button re-sends an unanswered attempt AS ITSELF — the same
   * operation id and the same snapshot — so a request that did reach LEVANT is
   * replayed rather than applied twice. `fresh` reads Starlink anew whatever is
   * on record: Execute All wants the state AFTER its own operations.
   *
   * The record is written BEFORE the request, like the billing one: if the
   * answer is lost, the retry still carries this id. Only an answer, or a
   * refusal that is itself an answer, clears it.
   */
  /*
   * `lineAccount`: name the account from the service line's own document, not
   * the address bar. A post-operation sync retried later runs on whatever page
   * is open then — possibly another account's — and the snapshot must still
   * describe the line the operation touched, or nothing (a failed read).
   */
  const runProviderSync = async ({ fresh, correlationId = null, serviceLineId = null, lineAccount = false, lease = null, reviewedUpgradeConfirmation = null }) => {
    const sl = serviceLineId || findServiceLineId();
    if (!sl) throw new Error(EXT_STRINGS.ops_service_line_missing);

    const pending = fresh ? null : OPS_SYNC_RESULT.pendingFor(await readSyncPending(), sl, Date.now());
    const snapshot = pending
      ? pending.snapshot
      : await OPS_PROVIDER_SNAPSHOT.collect({
          get: apiGet,
          getServiceLine: fetchServiceLine,
          href: lineAccount ? null : location.href,
          serviceLineId: sl,
          operationId: crypto.randomUUID(),
          extensionVersion: chrome.runtime.getManifest().version,
          observedAt: new Date().toISOString(),
          correlationId: correlationId || (await recentCorrelation(sl)),
        });

    const reviewToken = lease ? null : (reviewedUpgradeConfirmation || pending?.reviewedUpgradeConfirmation || null);
    await writeSyncPending({ key: sl, savedAt: pending ? pending.savedAt : Date.now(), snapshot: snapshot,
      ...(reviewToken ? { reviewedUpgradeConfirmation: reviewToken } : {}) });

    // An automatic sync carries its queue lease; the worker sends it only
    // under the pairing that lease was taken in.
    const res = await ops("opsProviderSync", lease ? { snapshot: snapshot, autoSync: lease } : { snapshot: snapshot, ...(reviewToken ? { reviewedUpgradeConfirmation: reviewToken } : {}) });
    if (res && res.ok) {
      await clearSyncPending();
      return { answered: true, view: OPS_SYNC_RESULT.describe(res.result), response: res };
    }
    if (!OPS_SYNC_RESULT.isUncertain(res)) await clearSyncPending();
    return { answered: false, view: OPS_SYNC_RESULT.describeFailure(res), response: res };
  };

  // ---------- Automatic LEVANT sync after an operation ----------
  //
  // Every successful operation whose effect a sync writes asks HERE, and the
  // WORKER keeps the request until LEVANT answers: pinned to the line, fresh
  // on every attempt, after the operation's own event, and — for a pause
  // Starlink scheduled — once more when a fresh read shows the stop. Retried
  // on this page's timer and on the next Starlink page while it cannot run;
  // with no Starlink page open, nothing runs. Only the sync is ever repeated —
  // never the Starlink write. «مزامنة LEVANT» stays as a fallback.
  // See ops/post-operation-sync.js and auto-sync-queue.js.
  const notify = (text, ok, sticky) => {
    if (document.body && !document.getElementById("slrc-toast")) document.body.appendChild(toast);
    showToast(text, ok, sticky);
  };

  // The worker's answer, or null when it could not be reached.
  const autoSync = async (action, payload) => {
    const res = await ops("opsAutoSync", Object.assign({ action: action }, payload));
    return res && res.ok ? res.answer : null;
  };

  let postSyncTimer = null;
  /** What the employee is told of a change Starlink never showed, by the effect waited for. */
  const UNPROVEN_NOTICE = {
    data_blocks: "ops_autosync_data_blocks_unproven",
    plan_changed: "ops_autosync_plan_change_unproven",
    reactivated: "ops_autosync_reactivation_unproven",
  };
  /** …and while it is still waited for. */
  const AWAITING_NOTICE = {
    data_blocks: "ops_autosync_data_blocks_awaiting",
    plan_changed: "ops_autosync_plan_change_awaiting",
    reactivated: "ops_autosync_reactivation_awaiting",
  };

  const postSync = OPS_POST_SYNC.create({
    queue: {
      enqueue: (request) => autoSync("enqueue", { request: request }),
      claim: ({ serviceLineId = null } = {}) => autoSync("claim", { serviceLineId: serviceLineId }),
      report: ({ serviceLineId, token, verdict }) => autoSync("report", { serviceLineId: serviceLineId, token: token, verdict: verdict }),
      settle: ({ serviceLineId }) => autoSync("settle", { serviceLineId: serviceLineId }),
      nextDue: () => autoSync("nextDue", {}),
    },
    now: () => Date.now(),
    sync: ({ serviceLineId, correlationId, lease }) =>
      runProviderSync({ fresh: true, correlationId: correlationId, serviceLineId: serviceLineId, lineAccount: true, lease: lease }),
    // A data-block change is shown by the line's POOL: read it as the
    // automatic sync's own reads do, only for that effect.
    readLine: async (sl, effect) => {
      const line = { ...(await fetchServiceLine(sl)), service_line_id: sl };
      if (!effect || effect.kind !== "data_blocks") return line;
      const sub = line.content && line.content.subscription;
      const poolId = sub && typeof sub.dataPoolId === "string" && OPS_PROVIDER_SNAPSHOT.DATA_POOL_ID.test(sub.dataPoolId) ? sub.dataPoolId : null;
      const dataPool = poolId ? await apiGet(OPS_PROVIDER_SNAPSHOT.DATA_POOL_URL(poolId)) : null;
      return { ...line, data_pool: dataPool, observed_at: new Date().toISOString() };
    },
    proves: (proof, line, kind) => {
      if (kind === "data_blocks") {
        return OPS_DATA_BLOCK_CHANGE.observedChangeShown(proof, { serviceLine: line, dataPool: line.data_pool, observedAt: line.observed_at });
      }
      // A change for the next cycle is shown pending OR in place; anything else, in place.
      return kind === "plan_changed"
        ? OPS_PLAN_CHANGE.verifyLine(line, proof.subscriptionReferenceId, proof.productId, proof.timing === "next_cycle" ? "next_cycle" : "immediate", line.service_line_id).verified
        : OPS_REACTIVATION.verify(line, proof.subscriptionReferenceId, proof.productId, { fromStandby: proof.fromStandby }).verified;
    },
    schedule: (delay) => {
      clearTimeout(postSyncTimer);
      postSyncTimer = delay === null ? null : setTimeout(() => void postSync.resume(), delay);
    },
    // A retry that lands later, on whatever page is open, says so once.
    settled: (claim, sync, background) => {
      if (!background) return;
      notify(
        OPS_SYNC_RESULT.fill(EXT_STRINGS.ops_autosync_done_later, { line: claim.serviceLineId }) + (sync.view ? `\n${sync.view.text}` : ""),
        sync.view ? sync.view.ok : true,
        true,
      );
    },
    dropped: (claim, reason, sync) => {
      console.warn("[Ops] automatic LEVANT sync stopped", claim.serviceLineId, reason);
      // A change Starlink never showed is said: LEVANT kept the line as it
      // was, and the employee is the one who knows what was asked.
      const unproven = reason === "unproven" && claim.effect ? UNPROVEN_NOTICE[claim.effect.kind] : null;
      if (unproven) {
        notify(OPS_SYNC_RESULT.fill(EXT_STRINGS[unproven], { line: claim.serviceLineId }), false, true);
        return;
      }
      if (reason === "unproven") return; // A stop that never showed: nothing changed to sync.
      notify(OPS_SYNC_RESULT.fill(EXT_STRINGS.ops_autosync_gave_up, {
        line: claim.serviceLineId,
        reason: sync && sync.view ? sync.view.text : reason,
      }), false, true);
    },
  });

  // Every open Starlink page keeps a timer for the next due attempt, re-armed
  // whenever the worker changes the queue — so when the tab that took a sync
  // closes, another open tab picks it up once that attempt's lease lapses.
  chrome.storage.onChanged.addListener((changes, area) => {
    if (area === "local" && changes && Object.prototype.hasOwnProperty.call(changes, "opsAutoSyncQueue")) void postSync.arm();
  });

  /** What the durable sync did, in the shape every caller renders. */
  const autoSyncView = (outcome) => {
    const effectPending = outcome.effectPending === true;
    if (outcome.state === "synced") return { answered: true, queued: false, effectPending, view: outcome.sync.view };
    if (outcome.state === "pending") {
      // Waiting for Starlink to SHOW the operation is not waiting for LEVANT.
      const awaiting = outcome.reason === "awaiting_provider";
      return { answered: false, queued: true, awaiting, effectPending, view: { ok: true, text: EXT_STRINGS.ops_autosync_queued } };
    }
    if (outcome.state === "unavailable") return { answered: false, queued: false, unavailable: true, effectPending, view: { ok: false, text: EXT_STRINGS.ops_autosync_unavailable } };
    if (outcome.state === "superseded") return { answered: false, queued: false, effectPending, view: { ok: false, text: EXT_STRINGS.ops_autosync_superseded } };
    const text = outcome.sync && outcome.sync.view ? outcome.sync.view.text : EXT_STRINGS.ops_sync_failed;
    return { answered: false, queued: false, effectPending, view: { ok: false, text: text } };
  };

  /**
   * @param {{operation?: string, syncNow?: boolean, effect?: object}} follow
   *   what the operation was, whether the line is synced as it is now, and
   *   what it will still do (a scheduled stop, an unproven reactivation)
   */
  const requestAutoSync = async (serviceLineId, correlationId, follow = {}) =>
    autoSyncView(await postSync.request({
      serviceLineId: serviceLineId,
      correlationId: correlationId,
      operation: follow.operation || null,
      syncNow: follow.syncNow !== false,
      effect: follow.effect || null,
    }));

  /**
   * One more line for a pause's toast: when the stop's own sync will come —
   * only if the worker actually keeps it — or that it will not.
   */
  const pauseEffectNote = (sync, effect, effectiveDate) => {
    if (sync.unavailable || (effect && effect.immediate)) return "";
    return sync.effectPending
      ? `\n${OPS_SYNC_RESULT.fill(EXT_STRINGS.ops_autosync_effect_scheduled, { date: effectiveDate || (effect && effect.effectiveAt) || "" })}`
      : `\n${EXT_STRINGS.ops_autosync_effect_unknown}`;
  };

  // Uses the existing sync action, never an automatic observer or Execute All.
  // The only authority submitted is the server's opaque snapshot-bound token.
  const askSyncReview = (review, stillHere) => new Promise((resolve) => {
    const overlay = document.createElement("div");
    overlay.id = "slrc-modal";
    overlay.setAttribute("role", "dialog");
    overlay.setAttribute("aria-modal", "true");
    overlay.setAttribute("aria-label", EXT_STRINGS.ops_sync_review_title);
    const box = document.createElement("div");
    box.className = "slrc-modal-box";
    const title = document.createElement("h3");
    title.textContent = EXT_STRINGS.ops_sync_review_title;
    box.appendChild(title);
    const intro = document.createElement("p");
    intro.className = "slrc-modal-warning";
    intro.textContent = EXT_STRINGS.ops_sync_review_intro;
    box.appendChild(intro);
    const row = (label, value) => {
      const p = document.createElement("p"), name = document.createElement("strong");
      name.textContent = label + ": ";
      p.append(name, document.createTextNode(value || "—"));
      box.appendChild(p);
    };
    const price = (p) => [p.name, p.price_minor === null ? null : `${(p.price_minor / 100).toFixed(2)} ${p.currency || ''}`].filter(Boolean).join(' · ');
    row(EXT_STRINGS.ops_sync_account, review.account_number);
    row(EXT_STRINGS.ops_pause_service_line, review.service_line_id);
    row(EXT_STRINGS.ops_sync_review_from, price(review.from_plan));
    row(EXT_STRINGS.ops_sync_review_to, price(review.to_plan));
    const ack = document.createElement("label"), tick = document.createElement("input");
    ack.className = "slrc-modal-ack";
    tick.type = "checkbox";
    ack.append(tick, document.createTextNode(EXT_STRINGS.ops_sync_review_ack));
    box.appendChild(ack);
    const actionsRow = document.createElement("div");
    actionsRow.className = "slrc-modal-actions";
    const confirm = document.createElement("button"), cancel = document.createElement("button");
    confirm.type = cancel.type = "button";
    confirm.className = "slrc-modal-btn slrc-modal-primary";
    confirm.textContent = EXT_STRINGS.ops_sync_review_confirm;
    confirm.disabled = true;
    cancel.className = "slrc-modal-btn";
    cancel.textContent = EXT_STRINGS.ops_pause_cancel;
    let finished = false, trustedAck = false;
    const valid = () => stillHere() && Date.parse(review.expires_at) > Date.now();
    const finish = (answer) => {
      if (finished) return;
      finished = true;
      clearTimeout(timer);
      const watcherIndex = routeWatchers.indexOf(onRoute);
      if (watcherIndex !== -1) routeWatchers.splice(watcherIndex, 1);
      document.removeEventListener("keydown", onKey, true);
      overlay.remove();
      resolve(answer);
    };
    const onKey = (e) => { if (e.key === 'Escape') { e.stopPropagation(); finish(false); } };
    const onRoute = () => { if (!valid()) finish(false); };
    tick.addEventListener('change', (e) => { trustedAck = e.isTrusted && tick.checked; confirm.disabled = !trustedAck; });
    confirm.addEventListener('click', (e) => { if (e.isTrusted && trustedAck && tick.checked && valid()) finish(true); });
    cancel.addEventListener('click', () => finish(false));
    actionsRow.append(confirm, cancel);
    box.appendChild(actionsRow);
    overlay.appendChild(box);
    document.addEventListener('keydown', onKey, true);
    document.body.appendChild(overlay);
    // Share the existing route coordinator; no second polling loop.
    routeWatchers.push(onRoute);
    const timer = setTimeout(() => finish(false), Math.max(0, Date.parse(review.expires_at) - Date.now()));
    cancel.focus();
  });

  /*
   * The billing contact, as part of «مزامنة LEVANT» (2026-11-20): the same
   * flow as «حساب الفوترة» (ops/billing-replacement.js) in its sync mode —
   * it repairs roles and replaces a WRONG-day mailbox with LEVANT's, but
   * never creates one from nothing and never asks. Run BEFORE the provider
   * read, so LEVANT records the contact this left.
   */
  const reconcileBillingForSync = async () => withBillingLease(async () => {
    if (await readPending()) return { state: "blocked", reason: "billing_pending" };
    const providerAccountNumber = (await fetchAccountContext({ fresh: true })).accountNumber;
    // A create held for review on this account fences the flow here as the
    // pending slot did (review N2); a list the controller would refuse
    // (malformed, over the limit) fences every account. Validated by the
    // controller's own `reviewEntries`, never a second copy (follow-up review).
    const stored = await readReview(); // a storage or lease error still propagates
    let review;
    try { review = OPS_BILLING_RECOVERY.reviewEntries(stored); }
    catch { return { state: "blocked", reason: "billing_review" }; }
    if (review.some(e => e.record.providerAccountNumber === providerAccountNumber)) {
      return { state: "blocked", reason: "billing_review" };
    }
    const context = await billingContextNow();
    return OPS_BILLING_REPLACEMENT.reconcile(billingIo(context, crypto.randomUUID()), { mode: "sync" });
  });

  const runSyncAction = async (ctx) => {
    ctx.status("loading", EXT_STRINGS.ops_sync_running);
    try {
      const pinnedLine = findServiceLineId(), pinnedHref = location.href;
      let billing;
      try { billing = await reconcileBillingForSync(); }
      catch (e) { billing = { state: "blocked", reason: (e && e.reason) || "roles_check_unavailable", sentAny: Boolean(e && e.sentAny) }; }
      // A billing finding is its own section, never a hold on the sync.
      // The provider-sync path still performs its own identity/lease checks.
      if (location.href !== pinnedHref || findServiceLineId() !== pinnedLine) throw new Error(EXT_STRINGS.ops_sync_review_stale);
      let outcome = await runProviderSync({ fresh: false });
      const review = outcome.answered ? OPS_SYNC_RESULT.reviewOffer(outcome.response?.result) : null;
      if (review && review.service_line_id === pinnedLine) {
        const stillHere = () => onAllowedRoute() && findServiceLineId() === pinnedLine && location.href === pinnedHref;
        if (!stillHere()) throw new Error(EXT_STRINGS.ops_sync_review_stale);
        if (!(await askSyncReview(review, stillHere))) {
          ctx.status("error", EXT_STRINGS.ops_sync_not_done);
          showToast(stillHere() ? EXT_STRINGS.ops_sync_review_cancelled : EXT_STRINGS.ops_sync_review_stale, false, true);
          return;
        }
        if (!stillHere()) throw new Error(EXT_STRINGS.ops_sync_review_stale);
        // A new read and operation id; server checks the facts and authority
        // again. Never retry Starlink's paid operation and never loop prompts.
        outcome = await runProviderSync({ fresh: true, serviceLineId: pinnedLine, reviewedUpgradeConfirmation: review.token });
      }
      // Answered: the automatic sync of this line as it is now is settled. A
      // stop Starlink scheduled for later keeps its own sync for that date.
      if (outcome.answered) await postSync.settle(pinnedLine);
      // Two outcomes, two sections: the sync's and the billing contact's.
      const syncOk = outcome.answered && outcome.view.ok;
      const billingOk = billing.state === "complete";
      ctx.status(
        syncOk ? "success" : "error",
        !syncOk ? EXT_STRINGS.ops_sync_not_done : billingOk ? EXT_STRINGS.ops_sync_done : EXT_STRINGS.ops_sync_done_billing_finding,
      );
      showToast(OPS_SYNC_RESULT.fill(EXT_STRINGS.ops_sync_sections, {
        sync: outcome.view.text,
        billing: describeBilling(billing),
      }), syncOk && billingOk, true);
    } catch (e) {
      console.error("[Ops] provider sync", e);
      ctx.status("error", EXT_STRINGS.ops_sync_not_done);
      showToast(e.message || EXT_STRINGS.ops_sync_failed, false);
    }
  };

  /*
   * «تنفيذ الكل» as evidence a worker can read (0.23.1).
   *
   * The Hermes inventory runner presses this button for one account and must
   * know what each step did. The toast cannot tell it: several follow one
   * another, and a sync left in the queue wears the same colour as one done.
   * The button's label lasts only the cool-down. So, like «تقرير الجرد»'s
   * `#levant-inventory-result`, every run writes one hidden light-DOM node:
   * the run id, the version, the account and line it began on, each step's
   * outcome as a code, and the final state. Nothing here decides anything or
   * changes what the run does; it records what already happened, and only
   * names and codes — the sync's own sentence is the one text it keeps.
   */
  const EXECUTE_ALL_RESULT_ID = "levant-execute-all-result";
  const EXECUTE_ALL_PREFIX = "data-levant-execute-all-";
  const executeAllEvidence = (() => {
    const host = () => {
      let el = document.getElementById(EXECUTE_ALL_RESULT_ID);
      if (!el) {
        el = document.createElement("div");
        el.id = EXECUTE_ALL_RESULT_ID;
        el.hidden = true;
        document.body.appendChild(el);
      }
      return el;
    };
    const set = (fields) => {
      const el = host();
      for (const [key, value] of Object.entries(fields)) {
        if (value === null || value === undefined || value === "") el.removeAttribute(EXECUTE_ALL_PREFIX + key);
        else el.setAttribute(EXECUTE_ALL_PREFIX + key, String(value).slice(0, 2000));
      }
    };
    return {
      begin: () => {
        const el = host();
        for (const attr of [...el.attributes]) if (attr.name.startsWith(EXECUTE_ALL_PREFIX)) el.removeAttribute(attr.name);
        set({
          run: crypto.randomUUID(),
          state: "running",
          version: chrome.runtime.getManifest().version,
          "started-at": new Date().toISOString(),
          href: location.href,
          account: OPS_ACCOUNT_CONTEXT.accountNumberFromUrl(location.href),
          "service-line": findServiceLineId(),
        });
      },
      step: set,
      // Where the run ENDED, beside where it began: a run whose page moved to
      // another account or line part-way may have done its later steps there,
      // and a worker binding the evidence to one account must be able to see
      // that. Read defensively — the end is written even if the page is odd.
      end: (outcome) => {
        let endAccount = null, endLine = null;
        try { endAccount = OPS_ACCOUNT_CONTEXT.accountNumberFromUrl(location.href); } catch {}
        try { endLine = findServiceLineId(); } catch {}
        set({ "end-href": location.href, "end-account": endAccount, "end-service-line": endLine });
        set({ state: "done", outcome: outcome, "finished-at": new Date().toISOString() });
      },
    };
  })();

  const runExecuteAllAction = async (ctx) => {
    executeAllEvidence.begin();
    let outcome = "error";
    try {
      outcome = await runExecuteAll(ctx);
    } finally {
      // An exception is still an end: the runner reads `error`, never a run
      // that looks as if it were still going.
      executeAllEvidence.end(outcome);
    }
  };

  const runExecuteAll = async (ctx) => {
    ctx.status("loading", "⏳ جاري التنفيذ...");

    const errors = [];
    let rolesFinding = "";
    let billingOk = false;
    let dsOk = false;
    let report = "";

    // What this server supports. An unreachable probe keeps to the old run:
    // no sync, and the report still goes.
    const caps = await ops("opsCapabilities");
    const syncEnabled = Boolean(caps && caps.ok && caps.providerSync && caps.providerSync.mode !== "off");
    const sendTelegram = !(caps && caps.ok && caps.fullTelegram === false);

    // 1) Billing contact (CRITICAL — telegram only fires if this succeeds)
    let billingRecovered = false;
    try {
      const { created, email, kept, recovered, replaced, access, text } = await runBillingFlow();
      if (recovered && !accessSettled(access)) {
        // Identity and contact readback were proved during recovery, but role
        // completion may still be unresolved. Keep that distinction in the
        // worker evidence instead of calling a recovered commit full success.
        billingRecovered = true;
        executeAllEvidence.step({ billing: "recovered" });
        const recoveredLine = OPS_SYNC_RESULT.fill(EXT_STRINGS.ops_all_billing_recovered, { mailbox: email || "—" });
        errors.push(recoveredLine);
        showToast(recoveredLine, false);
      } else {
        billingOk = true;
        executeAllEvidence.step({
          billing: replaced ? "replaced" : created ? "created" : kept ? "kept" : "existing",
          "billing-access": access ? access.state : null,
          "billing-access-reason": access ? access.reason : null,
        });
        if (kept) {
          showToast(EXT_STRINGS.ops_billing_kept, true);
        } else {
          showToast(text || `✓ حساب الفوترة مسجَّل: ${email}`, true);
        }
        // Billing + Technical (owner, 2026-11-16) is part of the billing step:
        // not settled is a finding of THIS run, named — the contact itself stays
        // done, so the report still goes and nothing above is repeated.
        if (!accessSettled(access)) {
          rolesFinding = describeAccess(access);
          errors.push(`صلاحيات جهة الفوترة: ${rolesFinding}`);
        }
      }
    } catch (e) {
      console.error("[Ops Report] all → billing", e);
      errors.push(`حساب الفوترة: ${e.message}`);
      // A mismatch the employee (or a worker) cancelled is a conflict, named
      // by the decision's reason; anything else is a failure of the step.
      executeAllEvidence.step({ billing: e && e.billingStateMismatch ? "conflict" : "failed", "billing-reason": (e && e.reason) || null });
    }

    // 2) Data sharing
    try {
      const shared = await runDataSharingFlow();
      dsOk = true;
      executeAllEvidence.step({ "data-sharing": shared && shared.updated ? "updated" : "unchanged" });
    } catch (e) {
      console.error("[Ops Report] all → data sharing", e);
      errors.push(`مشاركة البيانات: ${e.message}`);
      executeAllEvidence.step({ "data-sharing": "failed" });
    }

    // 3) LEVANT sync — a FRESH read after billing and data sharing, so it
    //    records the state they produced. Its own outcome: a sync that fails
    //    does not undo the operations, and the report below does not wait on it.
    let syncState = "skipped";
    let syncView = null;
    if (syncEnabled) {
      const line = findServiceLineId();
      if (!line) {
        syncView = { ok: false, text: EXT_STRINGS.ops_service_line_missing };
        syncState = "failed";
      } else {
        // Durable, like every post-operation sync: if LEVANT cannot take it
        // now it is retried by itself, and the operations are not repeated.
        const outcome = await requestAutoSync(line, null);
        syncView = outcome.view;
        syncState = outcome.answered ? (outcome.view.ok ? "ok" : "finding") : outcome.queued ? "queued" : "failed";
      }
    }

    executeAllEvidence.step({ sync: syncState, "sync-text": syncView ? syncView.text : null });

    // 4) Build report AFTER billing+ds so it reflects the new state
    try {
      report = await buildReport();
    } catch (e) {
      console.error("[Ops Report] all → report", e);
      errors.push(`التقرير: ${e.message}`);
    }

    // 5) Copy to clipboard regardless
    if (report) {
      try { await copyToClipboard(report); } catch {}
    }

    // 6) Telegram — only if billing succeeded AND we have a report, and only
    //    while the server still wants the full legacy report.
    let telegramOk = false;
    let telegramFailure = "";
    let telegramDisabled = false;
    if (!billingOk) {
      telegramFailure = billingRecovered ? "لم يُفحص حساب الفوترة لهذا الحساب" : "فشل حساب الفوترة";
    } else if (!report) {
      telegramFailure = "فشل بناء التقرير";
    } else if (!sendTelegram) {
      telegramDisabled = true;
    } else {
      try {
        await sendReport(report);
        telegramOk = true;
      } catch (e) {
        console.error("[Ops Report] all → telegram", e);
        // Recorded as a delivery failure, NOT pushed onto `errors`.
        //
        // This used to only set a reason when the send was SKIPPED, so a send
        // that was attempted and threw — the ordinary network case — fell
        // through to the generic "فشل جزئي" with a raw error string. The
        // operator could not tell that billing and data sharing had already
        // succeeded, and the obvious reaction to that message is to press the
        // button again, which re-runs both of them.
        telegramFailure = e.message || "تعذّر الإرسال";
      }
    }

    executeAllEvidence.step({
      report: report ? "built" : "failed",
      telegram: telegramOk ? "sent" : telegramDisabled ? "disabled" : "failed",
      "telegram-reason": telegramOk || telegramDisabled ? null : telegramFailure,
    });

    const opsDone = Boolean(billingOk && dsOk && report && !rolesFinding);

    // 7) Final state. The provider operations, the sync and the report are
    //    separate outcomes, and the message never asks for work that landed.
    // Everything landed except the billing contact's roles: its own state, so
    // the message never invites a second «تنفيذ الكل» for one missing role.
    const rolesOnly = Boolean(rolesFinding && billingOk && dsOk && report);
    const state = rolesOnly ? "roles_finding" : OPS_SYNC_RESULT.executeAllState({
      opsDone: opsDone,
      sync: syncState,
      telegram: telegramOk ? "sent" : telegramDisabled ? "disabled" : "failed",
    });
    const reportNote = opsDone && !telegramOk && !telegramDisabled
      ? " " + OPS_SYNC_RESULT.fill(EXT_STRINGS.ops_all_report_not_sent, { reason: telegramFailure })
      : "";

    if (state === "roles_finding") {
      ctx.status("error", "⚠️ تم التنفيذ — صلاحيات الفوترة ناقصة");
      const lines = [EXT_STRINGS.ops_all_roles_finding, rolesFinding];
      if (syncView) lines.push(syncView.text);
      showToast(lines.join("\n") + reportNote, false, true);
    } else if (state === "success") {
      ctx.status("success", telegramOk ? "✅ تم الكل + أُرسل التقرير" : "✅ تم الكل");
      const done = telegramOk ? "تم تنفيذ جميع العمليات وإرسال التقرير" : "تم تنفيذ جميع العمليات";
      showToast(syncView ? `${done}\n${syncView.text}` : done, true, Boolean(syncView));
    } else if (state === "sync_queued") {
      // The operations landed; LEVANT will be synced by itself. Nothing to press.
      ctx.status("success", "✅ تم التنفيذ — المزامنة تلقائية");
      showToast(EXT_STRINGS.ops_all_sync_queued + reportNote, true, true);
    } else if (state === "sync_failed") {
      /*
       * The Starlink operations LANDED; LEVANT did not answer. Repeating
       * Execute All would repeat them — the retry is the sync alone.
       */
      ctx.status("error", "⚠️ تم التنفيذ — لم تتم المزامنة");
      showToast(OPS_SYNC_RESULT.fill(EXT_STRINGS.ops_all_sync_failed, { reason: syncView.text }) + reportNote, false);
    } else if (state === "sync_finding") {
      // LEVANT answered that it may not be written. Nothing to retry.
      ctx.status("error", "⚠️ تم التنفيذ — LEVANT لم يُحدَّث");
      showToast(OPS_SYNC_RESULT.fill(EXT_STRINGS.ops_all_sync_finding, { reason: syncView.text }) + reportNote, false);
    } else if (state === "delivery_failed") {
      /*
       * The operations LANDED. Only delivery did not.
       *
       * Said in those words on purpose: this is the one state where pressing
       * the button again would repeat work that already succeeded. The report
       * is on the clipboard from step 5, so the operator pastes it into the
       * group — that is the retry, and it costs nothing. 📋 التقرير rebuilds
       * and re-copies it without touching the account either.
       */
      ctx.status("error", "⚠️ تم التنفيذ — لم يُرسل");
      showToast(
        `نُفّذت العمليات بنجاح ولم يُرسل التقرير (${telegramFailure}). التقرير منسوخ — الصقه في المجموعة. لا تُعد الضغط.`,
        false,
      );
    } else {
      ctx.status("error", "❌ فشل جزئي");
      if (syncView) errors.push(`مزامنة LEVANT: ${syncView.text}`);
      showToast(errors.join(" | ") || "فشل غير معروف", false);
    }
    return state;
  };
  /*
   * Twice, then never again for this operation: Starlink applies a move into
   * Standby within seconds (`isStandbyPending` first), so one read can land
   * too early. Two fixed reads after the event — not a poll, and nothing
   * outlives them.
   */
  const OBSERVED_REREAD_DELAYS_MS = [3000, 10000];
  const rereadAfterObserved = () => {
    for (const delay of OBSERVED_REREAD_DELAYS_MS) {
      setTimeout(() => { if (workspace) void workspace.reread("action"); }, delay);
    }
  };

  // ---------- Operations made with Starlink's own buttons ----------
  //
  // inject.js sees exactly two writes on Starlink's page — a pause and a
  // subscription update — and posts the bare facts here. This side validates
  // them as untrusted (OPS_OPERATION_EVENTS.fromObserved), records ONE event
  // against the paired employee, and after a successful one runs a FRESH,
  // read-only LEVANT sync carrying the event's correlation, so the change is
  // not logged a second time as unexplained.
  //
  // Nothing here writes to Starlink. It never repeats the page's request and
  // never presses anything for the employee.
  window.addEventListener("message", (message) => {
    if (message.source !== window || message.origin !== location.origin) return;
    const observed = OPS_OPERATION_EVENTS.fromObserved(message.data);
    if (!observed) return;
    // Stamped HERE, as inject.js posts the answer it just saw — the same
    // moment, on this side of the wall. A time from the page world would be
    // one more thing the page could say.
    const observedAt = new Date().toISOString();

    // Starlink's own pause and plan dialogs live off /account/home, where the
    // menu is not mounted — `notify` attaches the toast for this answer alone.
    const tell = notify;
    // Which line to sync, fixed NOW: the one the observer read, else the one
    // this page shows while the operation happened — never a later page's.
    const target = OPS_POST_SYNC.followTarget(observed, findServiceLineId());

    void (async () => {
      const correlationId = crypto.randomUUID();
      const res = await reportOperation({
        operation: observed.operation,
        occurredAt: observedAt,
        source: observed.source,
        result: observed.result,
        correlationId: correlationId,
        serviceLineId: observed.serviceLineId,
        productId: observed.productId,
        errorCode: observed.errorCode,
        details: observed.details,
      });

      const label = EXT_STRINGS["ops_observed_" + observed.operation] || observed.operation;
      if (!observed.succeeded) {
        tell(OPS_SYNC_RESULT.fill(EXT_STRINGS.ops_observed_failed, { operation: label }), false);
        return;
      }
      // Starlink's own button changed the line — the employee putting it into
      // Standby by hand is the case this exists for: the screen reads again
      // so «إعادة التفعيل» becomes usable without a reload.
      rereadAfterObserved();

      // Not recorded is said as such — it used to read «سُجّلت» whatever
      // LEVANT answered. No sync follows: the change has no event to explain
      // it, and the employee knows to look.
      if (!(res && res.ok)) {
        tell(OPS_SYNC_RESULT.fill(EXT_STRINGS.ops_observed_not_recorded, { operation: label }), false, true);
        return;
      }
      const recorded = OPS_SYNC_RESULT.fill(
        EXT_STRINGS[res.queued ? "ops_observed_queued" : "ops_observed_recorded"],
        { operation: label },
      );
      // A line nobody can name cannot be synced: record, and stop there.
      if (!target) {
        tell(recorded, true, true);
        return;
      }
      await rememberCorrelation(target, correlationId);
      const caps = await ops("opsCapabilities");
      const syncEnabled = Boolean(caps && caps.ok && caps.providerSync && caps.providerSync.mode !== "off");
      if (!syncEnabled) {
        tell(recorded, true, true);
        return;
      }
      // Durable: an event still queued holds the sync, which is retried after
      // it arrives — the employee is never asked to press «مزامنة LEVANT». A
      // pause Starlink scheduled is synced again when a read shows the stop.
      // A data-block change, a plan change or a reactivation with a known
      // target is synced ONLY once a read shows it (the effect alone):
      // Starlink can trail its answer, and an earlier read would sync the
      // line as it was — the old plan, or still stopped (2026-11-11 review).
      const effect = OPS_POST_SYNC.effectFor(observed, observedAt);
      const blocks = observed.operation === "data_block_change";
      const waits = !!effect && effect.kind !== "stopped";
      const sync = await requestAutoSync(target, correlationId, {
        operation: observed.operation, effect: effect, syncNow: !waits,
      });
      const note = observed.operation === "service_pause" ? pauseEffectNote(sync, effect, null)
        : blocks && !effect ? `\n${EXT_STRINGS.ops_observed_data_block_change_untargeted}` : "";
      const text = waits && sync.awaiting ? EXT_STRINGS[AWAITING_NOTICE[effect.kind]] : sync.view.text;
      tell(`${recorded}\n${text}${note}`, sync.answered ? sync.view.ok : sync.queued, true);
    })();
  });

  // ---------- Actions: one implementation each, every surface ----------
  //
  // The functions above are the implementations; this is the only place they
  // are bound to an id. `available` is asked again when an action is invoked,
  // whatever a surface rendered before — and it holds only the CHEAP checks.
  // Each flow keeps its own authoritative ones on fresh reads: the
  // reactivation's evaluation, guard and post-Confirm re-read, the billing
  // reservation and its pending record, the pause's confirmation.
  const refuse = (reason, message) => ({ ok: false, reason: reason, message: message || null });
  const onAccountPage = () => (onAllowedRoute() ? true : refuse("wrong_page", EXT_STRINGS.act_refused_wrong_page));
  // Account actions that name a line only on the way (a report, a billing
  // follow-up sync): this page's lines are read first so that what they name
  // is never stale, and refusing is left to the flow itself.
  const onAccountPageWithLine = async () => {
    const page = onAccountPage();
    if (page !== true) return page;
    await ensureServiceLine();
    return true;
  };
  // The screen asks about the page it has just read; only a press reads
  // again. Asking a broken session once per button would be a burst of reads.
  const lineFor = async (context) => (context && context.phase === "display" ? findServiceLineId() : ensureServiceLine());
  const LINE_REFUSAL = {
    choose: "act_refused_choose_line",
    none: "act_refused_no_lines",
    mismatch: "act_refused_line_account_mismatch",
  };
  const onAccountLine = async (context) => {
    const page = onAccountPage();
    if (page !== true) return page;
    if (await lineFor(context)) return true;
    const lines = currentLineContext();
    // Starlink's session still coming up is not "this account has no line".
    if (!lines || lines.verdict === "transient") return refuse("starlink_loading", EXT_STRINGS.act_refused_starlink_loading);
    if (!lines.settled) return refuse("no_service_line", EXT_STRINGS.ops_service_line_unreadable);
    const key = LINE_REFUSAL[lines.state];
    return refuse("no_service_line", key ? EXT_STRINGS[key] : EXT_STRINGS.ops_service_line_missing);
  };

  /*
   * LEVANT's own answer on which account this page is, asked FRESH.
   *
   * Execute All is the one action whose LEVANT refusal used to arrive AFTER
   * a Starlink write: data sharing ran, then billing was refused for an
   * account LEVANT cannot name. When LEVANT says so before anything runs —
   * not found, two numbers, a device registered elsewhere, a contradiction —
   * nothing runs. An unreachable LEVANT is not an answer and changes nothing:
   * the flow runs as it always did and billing decides.
   */
  const levantRefusalFor = (resolution) => (OPS_WORKSPACE_MODEL.blocksWrites(resolution)
    ? refuse("levant_" + resolution.state, OPS_SYNC_RESULT.fill(EXT_STRINGS.act_refused_levant_unmatched, {
        reason: EXT_STRINGS["overlay_reason_" + resolution.reason] || resolution.reason,
      }))
    : null);

  /*
   * Fresh: the logins, the device, then LEVANT — the same evidence and the
   * same resolver a billing reservation uses. A login read that FAILED is not
   * "no login"; it is `unavailable`, which decides nothing. `pinnedLine`: the
   * device of the line an operation pinned (a plan change), rather than
   * whichever line the page shows by then.
   */
  const resolveLevantAccount = async (pinnedLine = null) => {
    const logins = await OPS_PROVIDER_SNAPSHOT.collectAliasEvidence(apiGet);
    if (logins.failed) return { state: OPS_WORKSPACE_MODEL.STATE.UNAVAILABLE, reason: "starlink_login_unreadable", account: null };
    let identity = null;
    try {
      if (pinnedLine) {
        const device = OPS_DEVICE_IDENTITY.deviceIdentity(await fetchServiceLine(pinnedLine));
        identity = device.ok ? device : null;
      } else {
        identity = await fetchDeviceIdentity();
      }
    } catch {}
    return OPS_WORKSPACE_MODEL.resolution(await ops("opsAccountContext", { aliasEvidence: logins.evidence, identity: identity }));
  };

  const levantRefusal = async () => levantRefusalFor(await resolveLevantAccount());

  actions.register("ops.executeAll", {
    available: async (context) => {
      const page = context.phase === "display" ? onAccountPage() : await onAccountPageWithLine();
      if (page !== true) return page;
      if (context.phase === "display") return context.levantRefusal || true;
      return (await levantRefusal()) || true;
    },
    execute: runExecuteAllAction,
    cooldownMs: 3500,
  });
  actions.register("ops.syncLevant", { available: onAccountLine, execute: runSyncAction, cooldownMs: 2500 });
  actions.register("ops.pause", { available: onAccountLine, execute: runPauseAction, cooldownMs: 3000 });
  actions.register("ops.reactivate", {
    available: async (context) => {
      const line = await onAccountLine(context);
      if (line !== true) return line;
      if (await recentlyReactivated(findServiceLineId())) return refuse("recent_reactivation", EXT_STRINGS.ops_reactivate_recent);
      // The panel's own evaluation of the reads it made; on execution the
      // flow evaluates its own fresh reads and refuses before any write.
      if (context.phase === "display" && context.reactivation && !context.reactivation.ok) return context.reactivation;
      return true;
    },
    execute: runReactivationAction,
    cooldownMs: 3000,
  });
  // No automated plan-change action is registered. The native-page observer,
  // readback and pending execution reconciliation remain available below.
  actions.register("ops.dataSharing", { available: onAccountPage, execute: runDataSharingAction, cooldownMs: 2500 });
  actions.register("ops.billingContact", {
    available: async (context) => {
      const page = context.phase === "display" ? onAccountPage() : await onAccountPageWithLine();
      if (page !== true) return page;
      // On execution the reservation itself is LEVANT's fresh answer.
      return (context.phase === "display" && context.levantRefusal) || true;
    },
    execute: runBillingAction,
    cooldownMs: 2500,
  });
  actions.register("ops.copyReport", {
    available: (context) => (context && context.phase === "display" ? onAccountPage() : onAccountPageWithLine()),
    execute: runReportAction,
    cooldownMs: 2000,
  });
  // Line-scoped like a write would be: with several lines and none picked it
  // is refused, never run on a line nobody chose.
  actions.register("ops.usageAnalysis", { available: onAccountLine, execute: runUsageAnalysisAction, cooldownMs: 2000 });
  // Read-only, account-wide (every line of the signed-in account), so it is
  // gated on the page, not a single picked line — a multi-line account is the
  // point, not a reason to refuse. It writes nothing and does not sync LEVANT.
  actions.register("ops.inventoryReport", { available: onAccountPage, execute: runInventoryReportAction, cooldownMs: 3000 });
  // Read-only diagnosis, like the inventory report: gated on the account page,
  // not a single picked line, because a multi-line account is the point. Writes
  // nothing and does not sync LEVANT.
  actions.register("ops.diagnostics", { available: onAccountPage, execute: runDiagnosticsAction, cooldownMs: 3000 });
  actions.register("ops.exportAccounts", { available: onAccountPage, execute: runExportAccountsAction, cooldownMs: 2500 });
  // Navigates away; the lock outlives the page.
  actions.register("starlink.logout", { available: onAccountPage, execute: runLogoutAction, cooldownMs: 10000 });

  const actionLabel = (id) => {
    const entry = OPS_ACTION_CATALOG.get(id);
    return (entry && EXT_STRINGS[entry.labelKey]) || id;
  };

  // A refusal is told — except a second press of an action already running,
  // which is not news.
  const REFUSAL_COPY = {
    busy: null,
    another_operation_running: EXT_STRINGS.act_refused_group_busy,
    extension_reloaded: EXT_STRINGS.act_refused_orphaned,
    wrong_page: EXT_STRINGS.act_refused_wrong_page,
  };

  /** Every surface's way in: invoke, and say why when nothing ran. */
  const invokeAction = async (id, source) => {
    const outcome = await actions.invoke(id, { source: source });
    if (outcome.invoked) {
      // What an account operation changed is read again — once, now.
      const entry = OPS_ACTION_CATALOG.get(id);
      if (entry && entry.scope === "account" && entry.risk !== "read" && workspace) void workspace.reread("action");
      return outcome;
    }
    const text = outcome.message
      || (Object.prototype.hasOwnProperty.call(REFUSAL_COPY, outcome.reason) ? REFUSAL_COPY[outcome.reason] : EXT_STRINGS.act_refused_unavailable);
    if (text) notify(text, false);
    return outcome;
  };

  // ---------- The LEVANT screen ----------
  //
  // `OPS_WORKSPACE` decides when to read and what a read means; this binds it
  // to the page. It reads on a meaningful event only — this page shown, the
  // account or line in the address bar changed, LEVANT restored, an operation
  // finished, «تحديث» — plus, while Starlink's own session is still coming
  // up, a few bounded retries (see workspace-controller.js). Never a timer
  // that outlives that.
  const two = (n) => String(n).padStart(2, "0");
  const formatInstant = (iso) => {
    const d = new Date(iso);
    if (Number.isNaN(d.getTime())) return iso;
    return `${d.getFullYear()}-${two(d.getMonth() + 1)}-${two(d.getDate())} ${two(d.getHours())}:${two(d.getMinutes())}`;
  };

  /*
   * Whether the reactivation could go, from the same evaluator the flow uses.
   * A running normal line is answered from the line document alone; an ended
   * or Standby line needs the reads the dialog would make. Display only — on
   * execution the flow reads and evaluates again before any write.
   */
  const reactivationForDisplay = async (sl, rawLine) => {
    const X = OPS_REACTIVATION;
    const sub = rawLine && rawLine.content ? rawLine.content.subscription : null;
    let state = { serviceLine: rawLine };
    if (X.isStandbyLine(rawLine) || !(sub && sub.active === true)) {
      try {
        state = await readReactivationState(sl);
      } catch {
        return refuse("read_failed", EXT_STRINGS.ops_reactivate_read_failed);
      }
    }
    // The path by the one classifier, on the change options when they were read.
    const standby = X.isStandbyLine(state.serviceLine, state.changeOptions);
    if (standby) state = { ...state, packages: await levantPlans(state) };
    const evaluation = standby ? X.evaluateStandby({ ...state, now: Date.now() }) : X.evaluate({ ...state, now: Date.now() });
    if (evaluation.ok) return { ok: true };
    if (evaluation.standbyWouldHelp) return refuse("use_standby", EXT_STRINGS.ops_reactivate_use_standby);
    const first = evaluation.reasons[0];
    return refuse(first, EXT_STRINGS["ops_reactivate_refused_" + first] || EXT_STRINGS.ops_generic_failure);
  };

  actions.register("levant.toggleOverlay", {
    available: onAccountPage,
    execute: () => overlay.setMinimized(!overlay.isMinimized(), true),
    cooldownMs: 0,
  });

  /*
   * One key handler for this page world: the auth helper's actions and these
   * share it. Quiet while one of this extension's dialogs is open — a key
   * pressed in a confirmation is never a second operation.
   */
  const shortcuts = OPS_SHORTCUTS.install({
    catalog: OPS_ACTION_CATALOG,
    registry: actions,
    isSuspended: () => Boolean(document.getElementById("slrc-modal") || document.querySelector(".smh-overlay")),
    onInvoke: (id) => void invokeAction(id, "shortcut"),
  });
  const shortcutLabel = (id) => {
    const settings = shortcuts.settings();
    const combo = settings.enabled ? settings.bindings[id] : null;
    return combo ? OPS_SHORTCUTS.format(combo, shortcuts.platform) : "";
  };

  const overlay = OPS_OVERLAY.createPanel({
    strings: EXT_STRINGS,
    registry: actions,
    invoke: (id) => void invokeAction(id, "overlay"),
    refresh: () => void workspace.refresh(),
    // The employee's pick among several lines, for this account, for this
    // page's life; read again at once so the screen and every action use it.
    chooseLine: (id) => void workspace.chooseLine(id),
    openDetails: (tab) => workspace.openDetails(tab),
    closeDetails: () => workspace.closeDetails(),
    shortcutLabel: shortcutLabel,
    // «⋯»: the login-wide actions, so the page's floating buttons can stay away.
    overflow: ["ops.exportAccounts", "starlink.logout"],
    onToggle: (minimized, byPerson) => {
      followLevant();
      if (byPerson && !minimized) void workspace.refresh();
    },
  });

  /*
   * Starlink's own successful reads of the two things LEVANT's bootstrap
   * needs — the line list and the signed-in login — prove its session is up.
   * Resource Timing says when one finished and with which status; no body or
   * header is read, and only the path is matched. Our own reads show up here
   * too, which is
   * why the controller only counts a read that STARTED after its own last
   * answer.
   */
  const READINESS_READ = /^https:\/\/(?:www\.)?starlink\.com\/api\/(?:webagg\/v2\/accounts\/service-lines|auth-rp\/auth\/user|auth\/auth\/user)(?:[?#]|$)/;
  const observeReadiness = (callback) => {
    if (typeof PerformanceObserver !== "function") return () => {};
    let observer;
    try {
      observer = new PerformanceObserver((list) => {
        for (const entry of list.getEntries()) {
          if ((entry.initiatorType === "fetch" || entry.initiatorType === "xmlhttprequest")
            && entry.responseStatus === 200 && READINESS_READ.test(entry.name)) {
            callback(performance.timeOrigin + entry.startTime);
          }
        }
      });
      observer.observe({ type: "resource" });
    } catch {
      return () => {};
    }
    return () => observer.disconnect();
  };

  /*
   * The ONE provider request the workspace makes that is not a GET: Starlink's
   * device telemetry CACHE query, exactly as its own device page sends it.
   * Shown to be a read on the live site (2026-10-03) before it was used: the
   * body is a filter on device ids and nothing else, the path is a cache of
   * telemetry, the answer is telemetry columns, and Starlink's page sends it
   * by itself every time a device is shown. The URL is fixed here, the body
   * is built here, and the ids are checked against the two id shapes Starlink
   * queries with, so the workspace can name devices and nothing more.
   * Starlink's device COMMAND channel (its `Device` RPC) is never used.
   */
  const TELEMETRY_URL = "/api/device-data/cache/v1/telemetry/external";
  const TELEMETRY_DEVICE = /^(?:ut[0-9a-f]{8}-[0-9a-f]{8}-[0-9a-f]{8}|Router-[0-9A-Fa-f]{16,32})$/;
  const queryTelemetry = async (deviceIds) => {
    const ids = (Array.isArray(deviceIds) ? deviceIds : []).filter((id) => typeof id === "string" && TELEMETRY_DEVICE.test(id)).slice(0, 5);
    if (ids.length === 0) throw new Error("no_device");
    const res = await fetch(TELEMETRY_URL, {
      method: "POST",
      credentials: "include",
      headers: { "Content-Type": "application/json", Accept: "application/json" },
      signal: starlinkReadSignal(),
      body: JSON.stringify({ filters: [{ operator: "in", field: "DeviceId", value: ids }] }),
    });
    if (!res.ok) throw new Error(`HTTP ${res.status}`);
    return res.json();
  };

  workspace = OPS_WORKSPACE.createController({
    get: apiGet,
    telemetry: queryTelemetry,
    worker: ops,
    href: () => location.href,
    onPage: onAllowedRoute,
    panel: overlay,
    // What each action says about THIS page — kept by the screen until the
    // next read. Never the locks: an operation's cool-down is asked live
    // (`actions.blocked`) at every render, or it outlives itself here.
    availability: async ({ levant, reactivation }) => {
      const display = { phase: "display", levant: levant, levantRefusal: levantRefusalFor(levant), reactivation: reactivation };
      const answers = {};
      for (const entry of actions.list({ overlay: true })) answers[entry.id] = await actions.semanticAvailability(entry.id, display);
      return answers;
    },
    reactivationForDisplay: reactivationForDisplay,
    strings: EXT_STRINGS,
    formatInstant: formatInstant,
    formatMoney: formatMoney,
    version: chrome.runtime.getManifest().version,
    setTimer: (fn, ms) => setTimeout(fn, ms),
    clearTimer: (id) => clearTimeout(id),
    now: () => Date.now(),
    observeReadiness: observeReadiness,
  });

  /*
   * LEVANT follows the page: on the account page it is the screen, expanded
   * on the operations view whenever the employee ARRIVES there (a minimize
   * lasts while they stay), read again whenever the account or line in the
   * address bar changes, and gone from every other page.
   */
  let overlayPage = null;
  const overlayFollowRoute = () => {
    if (!onAllowedRoute()) {
      if (overlayPage !== null) workspace.leave();
      overlayPage = null;
      overlay.unmount();
      followLevant();
      return;
    }
    const arriving = overlayPage === null;
    overlay.mount();
    if (arriving) overlay.setMinimized(false, false);
    followLevant();
    if (location.href !== overlayPage) {
      overlayPage = location.href;
      // Another account or line: the details of the last one must not stay
      // on screen, so the operations view opens with the new read.
      overlay.resetView();
      void workspace.arrive();
    }
  };
  levantShown = () => ({ present: overlay.host.isConnected, expanded: !overlay.isMinimized() });
  routeWatchers.push(overlayFollowRoute);
  overlayFollowRoute();

  // The menu renders what the registry says; it holds no state of its own.
  const renderMenu = () => {
    for (const [el, id] of MENU_ACTIONS) {
      const state = actions.state(id);
      setBtnState(el, state.status === "idle" ? null : state.status, state.text || actionLabel(id));
      el.disabled = actions.blocked(id) !== null;
    }
  };
  actions.subscribe(renderMenu);
  actions.subscribe(() => overlay.renderActions());
  // A person's click only: the menu is in the page's DOM, and a script there
  // can click it programmatically. Keyboard activation of a focused button is
  // a trusted click too.
  for (const [el, id] of MENU_ACTIONS) {
    el.addEventListener("click", (e) => { if (e.isTrusted) void invokeAction(id, "menu"); });
  }
  logoutBtn.addEventListener("click", (e) => { if (e.isTrusted) void invokeAction("starlink.logout", "menu"); });

  // A Starlink page loading finishes what an earlier page could not: a sync
  // kept after a SUCCESSFUL operation, or a scheduled stop now due. With
  // nothing kept this asks the worker once and does nothing else — a page
  // load alone never syncs anything.
  void postSync.resume();
})();
