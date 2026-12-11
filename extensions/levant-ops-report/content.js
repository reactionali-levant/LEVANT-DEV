(() => {
  if (window.__slrcInjected) return;
  window.__slrcInjected = true;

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

  const ACC_RE = /ACC-[A-Z0-9]{2,}(?:-[A-Z0-9]+){1,5}/;
  const SL_RE = /SL-[A-Z0-9]{2,}(?:-[A-Z0-9]+){1,5}/;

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
  logoutBtn.title = "تسجيل الخروج";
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
  btn.textContent = "📋 التقرير";

  const addBtn = document.createElement("button");
  addBtn.id = "slrc-add-btn";
  addBtn.className = "slrc-menu-item";
  addBtn.type = "button";
  addBtn.textContent = "➕ حساب الفوترة";

  const dsBtn = document.createElement("button");
  dsBtn.id = "slrc-ds-btn";
  dsBtn.className = "slrc-menu-item";
  dsBtn.type = "button";
  dsBtn.textContent = "🔒 مشاركة البيانات";

  const pauseBtn = document.createElement("button");
  pauseBtn.id = "slrc-pause-btn";
  pauseBtn.className = "slrc-menu-item";
  pauseBtn.type = "button";
  pauseBtn.textContent = "⏸️ إيقاف مؤقت";

  const allBtn = document.createElement("button");
  allBtn.id = "slrc-all-btn";
  allBtn.className = "slrc-menu-item";
  allBtn.type = "button";
  allBtn.textContent = "⚡ تنفيذ الكل + إرسال التقرير";

  const accBtn = document.createElement("button");
  accBtn.id = "slrc-acc-btn";
  accBtn.className = "slrc-menu-item";
  accBtn.type = "button";
  accBtn.textContent = "⬇️ سحب الحسابات";

  menu.appendChild(allBtn);
  menu.appendChild(pauseBtn);
  menu.appendChild(dsBtn);
  menu.appendChild(addBtn);
  menu.appendChild(btn);
  menu.appendChild(accBtn);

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

  const reconcileRoute = () => {
    redirectPendingToAccountHome();
    if (onAllowedRoute()) mount();
    else unmount();
    if (onHomeRoute()) mountHomeLogin();
    else unmountHomeLogin();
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

  // ---------- Logout button ----------
  // No confirmation popup — the action is reversible (just log back in)
  // and a popup adds friction every single time. One click = done.
  logoutBtn.addEventListener("click", async () => {
    if (logoutBtn.disabled) return;
    logoutBtn.disabled = true;
    logoutBtn.style.opacity = "0.6";
    logoutBtn.style.cursor = "wait";
    try {
      await fetch("/api/auth/v1/session", {
        method: "DELETE",
        credentials: "include",
        headers: { Accept: "application/json" },
      });
    } catch (e) {
      // Even if the DELETE fails (network, etc.) we still redirect to
      // login so the user isn't stuck.
      console.error("[Ops Report] logout DELETE failed", e);
    }
    // Do not hard-code Starlink's long /auth/login?ReturnUrl=... URL.
    // It contains per-flow OAuth values (state, nonce, code_challenge).
    // Hitting /account/home lets Starlink generate a fresh login URL
    // whose return target is the account page.
    window.location.href = "/account/home";
  });

  const setBtnState = (el, state, text) => {
    el.classList.remove("slrc-loading", "slrc-success", "slrc-error");
    if (state) el.classList.add(`slrc-${state}`);
    el.textContent = text;
  };
  const setBtn = (state, text) => setBtnState(btn, state, text);
  const setAddBtn = (state, text) => setBtnState(addBtn, state, text);
  const setDsBtn = (state, text) => setBtnState(dsBtn, state, text);
  const setPauseBtn = (state, text) => setBtnState(pauseBtn, state, text);
  const setAllBtn = (state, text) => setBtnState(allBtn, state, text);
  const setAccBtn = (state, text) => setBtnState(accBtn, state, text);

  const showToast = (msg, ok = true) => {
    toast.textContent = msg;
    toast.style.background = ok ? "rgba(26,127,55,0.95)" : "rgba(179,36,36,0.95)";
    toast.classList.add("slrc-show");
    setTimeout(() => toast.classList.remove("slrc-show"), 2200);
  };

  // ---------- ID extraction ----------
  const searchEverywhere = (re) => {
    let m = location.href.match(re);
    if (m) return m[0];
    if (document.body) {
      m = document.body.innerText.match(re);
      if (m) return m[0];
    }
    m = document.documentElement.innerHTML.match(re);
    if (m) return m[0];
    try {
      for (let i = 0; i < localStorage.length; i++) {
        const k = localStorage.key(i);
        const v = localStorage.getItem(k) || "";
        m = (k + " " + v).match(re);
        if (m) return m[0];
      }
    } catch {}
    try {
      for (let i = 0; i < sessionStorage.length; i++) {
        const k = sessionStorage.key(i);
        const v = sessionStorage.getItem(k) || "";
        m = (k + " " + v).match(re);
        if (m) return m[0];
      }
    } catch {}
    try {
      m = document.cookie.match(re);
      if (m) return m[0];
    } catch {}
    return null;
  };

  const findAccountNumber = () => searchEverywhere(ACC_RE);
  const findServiceLineId = () => searchEverywhere(SL_RE);

  const fetchAccountNumberFromApi = async () => {
    try {
      const r = await fetch("/api/accounts/v2/accounts?limit=1", {
        credentials: "include",
        headers: { Accept: "application/json" },
      });
      if (!r.ok) return null;
      const j = await r.json();
      const c = j && j.content;
      if (!c) return null;
      if (c.accountNumber) return c.accountNumber;
      if (Array.isArray(c.results) && c.results[0] && c.results[0].accountNumber) {
        return c.results[0].accountNumber;
      }
      const m = JSON.stringify(j).match(ACC_RE);
      return m ? m[0] : null;
    } catch {
      return null;
    }
  };

  // ---------- Fetch helper ----------
  const apiGet = async (url) => {
    const res = await fetch(url, {
      method: "GET",
      credentials: "include",
      headers: { Accept: "application/json" },
    });
    if (!res.ok) throw new Error(`HTTP ${res.status}`);
    return res.json();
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
  const buildServiceLineData = async (sl) => {
    try {
      const j = await apiGet(`/api/webagg/v2/accounts/service-line/${encodeURIComponent(sl)}`);
      const ut =
        j && j.content && Array.isArray(j.content.userTerminals)
          ? j.content.userTerminals[0]
          : null;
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

  const fetchLatestInvoice = async () => {
    try {
      const j = await apiGet("/api/webagg/v1/public/billing/invoice-balances/0?limit=10&sortOrder=2");
      const results = (j && j.content && j.content.results) || [];
      return results[0] || null;
    } catch {
      return null;
    }
  };

  const pickAmountCandidate = (candidates) => {
    const valid = candidates.filter((c) =>
      c && Number.isFinite(Number(c.amount)) && c.currency,
    );
    if (!valid.length) return null;
    valid.sort((a, b) => {
      // Lower priority number = more reliable source.
      const pa = a.priority == null ? 99 : a.priority;
      const pb = b.priority == null ? 99 : b.priority;
      if (pa !== pb) return pa - pb;
      // Prefer a non-zero recurring invoice/payment amount over a zero balance.
      const za = Number(a.amount) === 0 ? 1 : 0;
      const zb = Number(b.amount) === 0 ? 1 : 0;
      if (za !== zb) return za - zb;
      return 0;
    });
    return valid[0];
  };

  const formatMoney = (amount, currency) => {
    if (amount === null || amount === undefined || currency === null || currency === undefined) return "";
    const n = Number(amount);
    if (!Number.isFinite(n)) return "";
    const clean = Number.isInteger(n) ? String(n) : n.toFixed(2).replace(/0+$/, "").replace(/\.$/, "");
    return `${clean} ${currency}`.trim();
  };

  const fetchSubscriptionPrice = async (acc, sl) => {
    const candidates = [];
    const addCandidate = (amount, currency, priority) => {
      if (amount === null || amount === undefined || currency === null || currency === undefined) return;
      const n = Number(amount);
      if (!Number.isFinite(n)) return;
      candidates.push({ amount: n, currency: String(currency), priority });
    };

    // Best signal for the real subscription price: the plan change-options payload.
    // It exposes currentProduct.customerFacingPrice and recurringCharges for the
    // active plan, not balance/due/invoice amounts.
    if (sl) {
      try {
        const j = await apiGet(`/api/webagg/v1/public/subscriptions/change-options/${encodeURIComponent(sl)}`);
        const current = j && j.content && j.content.currentProduct;
        if (current) {
          const currency = current.isoCurrencyCode;
          const productId = current.productId;
          const options = (j && j.content && Array.isArray(j.content.changeOptions) && j.content.changeOptions) || [];
          const currentOption = options.find((o) =>
            o && o.productResponse && o.productResponse.productId === productId,
          );
          if (currentOption && Array.isArray(currentOption.variants)) {
            for (const variant of currentOption.variants) {
              if (variant && Array.isArray(variant.recurringCharges)) {
                const recurring = variant.recurringCharges.find((c) =>
                  c && c.productId === productId && Number(c.productType) === 0,
                );
                if (recurring) addCandidate(recurring.amount, recurring.isoCurrencyCode || currency, 0);
              }
              addCandidate(variant && variant.recurringAmount, currency, 0);
            }
          }
          addCandidate(current.customerFacingPrice, currency, 0);
        }
      } catch {}
    }

    // Fallback: invoice/order totals. Use totalAmount, not outstandingBalance,
    // because outstanding can be 0 after payment or larger than the plan price
    // if multiple invoices are due.
    try {
      const j = await apiGet("/api/billing/v1/public/balance/order-or-invoice?pageIndex=0&limit=10&excludeFullyInvoicedOrders=true&sortOrder=2&orderVersion=1");
      const results = (j && j.content && Array.isArray(j.content.results) && j.content.results) || [];
      for (const r of results) addCandidate(r && r.totalAmount, r && r.isoCurrencyCode, 1);
    } catch {}

    // Older billing endpoint used by the quick report; keep as a strong fallback.
    try {
      const j = await apiGet("/api/webagg/v1/public/billing/invoice-balances/0?limit=10&sortOrder=2");
      const results = (j && j.content && Array.isArray(j.content.results) && j.content.results) || [];
      for (const r of results) {
        addCandidate(
          r && (r.totalAmount ?? r.amount ?? r.invoiceAmount),
          r && (r.isoCurrencyCode || r.currencyCode),
          2,
        );
      }
    } catch {}

    // Payment history can reflect the recurring subscription charge even when the
    // current balance is 0, but it may include failed attempts, so it is lower priority.
    if (acc) {
      try {
        const j = await apiGet(`/api/billing/v1/public/payment/with-invoices?limit=10&page=0&excludeReversedExternal=true`);
        const results = (j && j.content && Array.isArray(j.content.results) && j.content.results) || [];
        for (const r of results) addCandidate(r && r.amount, r && r.currencyCode, 3);
      } catch {}
      try {
        const j = await apiGet(`/api/webagg/v1/public/payments/account/${encodeURIComponent(acc)}?limit=10&page=0&orderByDesc=true`);
        const results = (j && j.content && Array.isArray(j.content.results) && j.content.results) || [];
        for (const r of results) addCandidate(r && r.amount, r && r.isoCurrencyCode, 4);
      } catch {}
    }

    // Lowest priority: payable balance. This may be 0 or may include more than one
    // invoice, so only use it if no better price-like amount is available.
    try {
      const j = await apiGet("/api/webagg/v1/public/billing/payable-balances");
      const balances = (j && j.content && Array.isArray(j.content.balances) && j.content.balances) || [];
      for (const b of balances) addCandidate(b && b.dueAmount, b && b.isoCurrencyCode, 9);
    } catch {}

    const chosen = pickAmountCandidate(candidates);
    return chosen ? formatMoney(chosen.amount, chosen.currency) : "";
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
      if (day == null) return "";
      const n = Number(day);
      if (!Number.isFinite(n) || n < 1 || n > 31) return "";
      const now = new Date();
      let target = new Date(now.getFullYear(), now.getMonth(), n);
      if (target <= now) target = new Date(now.getFullYear(), now.getMonth() + 1, n);
      return `${target.getDate()}/${target.getMonth() + 1}/${target.getFullYear()}`;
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

  // Subscription label override (productId → Arabic label).
  // Per the approved report schema the price is included inline with
  // the plan name (single PLAN_TYPE line) and only known plans get a
  // line at all — unknown productIds produce no line.
  const SUBSCRIPTION_LABELS = {
    "cy-consumer-subscription-roam-100": "باقة 100 غيغا 60$",
  };

  // ---------- Build report (quick-report style) ----------
  const buildReport = async () => {
    let acc = findAccountNumber();
    const sl = findServiceLineId();
    if (!acc) acc = await fetchAccountNumberFromApi();
    if (!acc) throw new Error("لم يتم العثور على رقم الحساب");
    if (!sl) throw new Error("لم يتم العثور على Service Line — افتح صفحة الاشتراك أولاً");

    const [accInfo, slData, invoice, dueDate, billingContact, subscriptionPrice, paymentDueNote] = await Promise.all([
      buildAccountInfo(acc),
      buildServiceLineData(sl),
      fetchLatestInvoice(),
      fetchBillingDueDate(),
      fetchBillingContactRaw(),
      fetchSubscriptionPrice(acc, sl),
      fetchPaymentDueNote(),
    ]);
    const accName = accInfo.name;
    const accEmail = accInfo.email;

    // ── Derived values per the approved schema ──
    const invoiceDue = invoice && invoice.periodEndDate ? fmtShortDate(invoice.periodEndDate) : "";
    const dueText = invoiceDue || dueDate || "";

    // STATUS: plain Arabic, no emoji.
    let statusText = "";
    if (slData.isSuspended === true) statusText = "موقوف";
    else if (slData.isPaused === true) statusText = "إيقاف مؤقت";
    else if (slData.active === true) statusText = "فعال";
    else if (slData.active === false) statusText = "غير فعال";

    // PLAN_TYPE: only known plans get a label (no raw productId leak).
    const planLabel = SUBSCRIPTION_LABELS[slData.productId] || "";

    // FINANCIAL_STATUS: plan name + the best available recurring amount.
    const financialPlanName = slData.productDescription || planLabel || slData.productId || "";
    const financialStatus = [financialPlanName, subscriptionPrice].filter(Boolean).join(" - ");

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
      ["DUE_DATE",     dueText],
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

  // ---------- Report button ----------
  btn.addEventListener("click", async () => {
    if (btn.classList.contains("slrc-loading")) return;
    setBtn("loading", "⏳ جاري التحميل...");
    try {
      const report = await buildReport();
      await copyToClipboard(report);
      setBtn("success", "✅ تم النسخ");
      showToast("تم نسخ التقرير", true);
      setTimeout(() => setBtn(null, "📋 التقرير"), 2000);
    } catch (e) {
      console.error("[Ops Report]", e);
      setBtn("error", "❌ خطأ");
      showToast(e.message || "خطأ", false);
      setTimeout(() => setBtn(null, "📋 التقرير"), 2500);
    }
  });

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

  accBtn.addEventListener("click", async () => {
    if (accBtn.disabled || accBtn.classList.contains("slrc-loading")) return;
    accBtn.disabled = true;
    setAccBtn("loading", "⏳ جاري السحب...");

    let numbers = null;
    try {
      numbers = await fetchAllAccountNumbers();
      if (numbers.length === 0) throw new Error("لا توجد أرقام حسابات في الاستجابة");

      downloadBytes(
        await accountsFileName(),
        buildAccountsWorkbook(numbers),
        "application/vnd.openxmlformats-officedocument.spreadsheetml.sheet",
      );
      setAccBtn("success", `✅ ${numbers.length} حساب`);
      showToast(`تم تنزيل ${numbers.length} رقم حساب`, true);
    } catch (e) {
      console.error("[Ops Report] accounts export", e);

      // The fetch is the slow, rate-limited half. If it already succeeded and
      // only the file write failed, hand the list over through the clipboard
      // rather than making the user pull it again.
      if (numbers && numbers.length > 0) {
        try {
          await copyToClipboard(numbers.join("\n"));
          setAccBtn("success", `📋 ${numbers.length} حساب`);
          showToast("تعذّر التنزيل — نُسخت الأرقام بدل ذلك", true);
        } catch {
          setAccBtn("error", "❌ خطأ");
          showToast(e.message || "خطأ", false);
        }
      } else {
        setAccBtn("error", "❌ خطأ");
        showToast(e.message || "خطأ", false);
      }
    } finally {
      setTimeout(() => {
        setAccBtn(null, "⬇️ سحب الحسابات");
        accBtn.disabled = false;
      }, 2500);
    }
  });

  // ---------- Add Billing Contact ----------
  const BILLING_DOMAIN = "shamstar.site";
  const FIXED_GIVEN_NAME = "Ahmad";
  const FIXED_PHONE = "+90 551 178 56 70";
  const FIXED_LOCALE = "en-US";
  const FIXED_ROLES = [1004];

  const BLOCKED_BILLING_EMAILS = new Set(
    [
      "bg-1",
      "bg-2",
      "bg-3",
      "bg-4",
      "bg-5",
      "bg-6",
      "bg-8",
      "bg-12",
      "bg-13",
      "bg-14",
      "bg-15",
      "bg-16",
      "bg-17",
      "bg-18",
      "bg-18-01",
      "bg-19",
      "bg-19-01",
      "bg-20",
      "bg-21",
      "bg-22",
      "bg-23",
      "bg-24",
      "bg-25",
      "bg-26",
      "bg-26-01",
      "bg-27",
      "bg-28",
      "bg-28-01",
      "bg-28-02",
    ].map((local) => `${local}@${BILLING_DOMAIN}`.toLowerCase()),
  );

  const normEmail = (e) => (e == null ? "" : String(e).trim().toLowerCase());

  const fetchBillingDay = async () => {
    const j = await apiGet("/api/webagg/v1/public/subscriptions/query?limit=1");
    const candidates = [
      j && j.content && Array.isArray(j.content.results) && j.content.results[0]
        ? j.content.results[0].billingDayOfMonth
        : undefined,
      j && j.content ? j.content.billingDayOfMonth : undefined,
      j && Array.isArray(j.results) && j.results[0]
        ? j.results[0].billingDayOfMonth
        : undefined,
    ];
    for (const v of candidates) {
      if (v !== undefined && v !== null) return v;
    }
    return undefined;
  };

  const normalizeBillingDay = (raw) => {
    if (raw === null || raw === undefined) return null;
    const n = Number(raw);
    if (!Number.isFinite(n) || !Number.isInteger(n)) return null;
    if (n < 1 || n > 31) return null;
    if (n >= 28) return 28;
    return n;
  };

  const buildCandidates = (day) => {
    const locals = [
      `bg-${day}`,
      `bg-${day}-01`,
      `bg-${day}-02`,
      `bg-${day}-03`,
      `bg-${day}-04`,
      `bg-${day}-05`,
    ];
    return locals.map((local) => {
      const email = `${local}@${BILLING_DOMAIN}`;
      const familyName = local.toUpperCase();
      return { email, familyName, name: `${FIXED_GIVEN_NAME} ${familyName}` };
    });
  };

  const pickFirstAllowed = (candidates) => {
    for (const c of candidates) {
      if (!BLOCKED_BILLING_EMAILS.has(normEmail(c.email))) return c;
    }
    return null;
  };

  const fetchExistingContacts = async () => {
    const j = await apiGet("/api/webagg/v3/accounts/contacts?page=0&limit=100");
    if (!j || !j.content || !Array.isArray(j.content.results)) {
      throw new Error("Unexpected contacts response shape");
    }
    return j.content.results;
  };

  const contactExists = (list, email) => {
    const target = normEmail(email);
    if (!target) return false;
    return list.some((c) => normEmail(c && c.email) === target);
  };

  const postBillingContact = async (chosen) => {
    const payload = {
      name: chosen.name,
      givenName: FIXED_GIVEN_NAME,
      familyName: chosen.familyName,
      roles: FIXED_ROLES.slice(),
      email: chosen.email,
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
    if (!res.ok) {
      const text = await res.text();
      throw new Error(`HTTP ${res.status} - ${text}`);
    }
  };

  const runBillingFlow = async () => {
    showToast("جلب يوم الفوترة...", true);
    let rawDay;
    try {
      rawDay = await fetchBillingDay();
    } catch {
      throw new Error("فشل في جلب يوم الفوترة");
    }
    const day = normalizeBillingDay(rawDay);
    if (day == null) throw new Error("يوم الفوترة غير صالح");

    const candidates = buildCandidates(day);
    const chosen = pickFirstAllowed(candidates);
    if (!chosen) throw new Error(`لا يوجد حساب فوترة متاح لليوم ${day}`);

    showToast("التحقق من حسابات الفوترة...", true);
    let existing;
    try {
      existing = await fetchExistingContacts();
    } catch {
      throw new Error("فشل في جلب حسابات الفوترة");
    }

    const hasBgContact = existing.some((c) =>
      normEmail(c && c.email).startsWith("bg-"),
    );
    if (hasBgContact) return { created: false, chosen, existingBg: true };

    if (contactExists(existing, chosen.email)) return { created: false, chosen };

    showToast(`حساب الفوترة المختار: ${chosen.email}`, true);
    try {
      await postBillingContact(chosen);
    } catch (e) {
      console.error("[Ops Report] POST failed", e);
      const msg = String((e && e.message) || "");
      if (msg.includes("MFA_PROTECTED_ENDPOINT")) {
        throw new Error("يتطلب تحقق إضافي (MFA) — نفّذ العملية يدويًا من موقع Starlink");
      }
      throw e;
    }
    return { created: true, chosen };
  };

  addBtn.addEventListener("click", async () => {
    if (addBtn.disabled || addBtn.classList.contains("slrc-loading")) return;
    addBtn.disabled = true;
    setAddBtn("loading", "⏳ جاري الإضافة...");
    try {
      const { created, chosen, existingBg } = await runBillingFlow();
      if (created) {
        setAddBtn("success", "✅ تمت الإضافة");
        showToast(`تم إنشاء حساب الفوترة: ${chosen.email}`, true);
      } else if (existingBg) {
        setAddBtn("success", "✓ موجود");
        showToast("يوجد حساب فوترة مسبقاً — لا داعي للإضافة", true);
      } else {
        setAddBtn("success", "✓ موجود");
        showToast("حساب الفوترة موجود مسبقاً", true);
      }
      setTimeout(() => {
        setAddBtn(null, "➕ حساب الفوترة");
        addBtn.disabled = false;
      }, 2000);
    } catch (e) {
      console.error("[Ops Report] add billing", e);
      setAddBtn("error", "❌ خطأ");
      showToast(e.message || "فشل إنشاء حساب الفوترة", false);
      setTimeout(() => {
        setAddBtn(null, "➕ حساب الفوترة");
        addBtn.disabled = false;
      }, 2500);
    }
  });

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
    let acc = findAccountNumber();
    if (!acc) acc = await fetchAccountNumberFromApi();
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
      try {
        await updateDataSharingPreference();
      } catch (e) {
        console.error("[Ops Report] data-sharing PUT failed", e);
        throw new Error(
          `فشل في تحديث حالة مشاركة البيانات — ${e && e.message ? e.message : ""}`.trim(),
        );
      }
      return { updated: true };
    }
    throw new Error("قيمة مشاركة البيانات غير صالحة");
  };

  dsBtn.addEventListener("click", async () => {
    if (dsBtn.disabled || dsBtn.classList.contains("slrc-loading")) return;
    dsBtn.disabled = true;
    setDsBtn("loading", "⏳ جاري الفحص...");
    try {
      const { updated } = await runDataSharingFlow();
      setDsBtn("success", "✅ تم");
      showToast(updated ? "تم إيقاف مشاركة البيانات بنجاح" : "مشاركة البيانات موقوفة بالفعل", true);
      setTimeout(() => {
        setDsBtn(null, "🔒 مشاركة البيانات");
        dsBtn.disabled = false;
      }, 2000);
    } catch (e) {
      console.error("[Ops Report] data sharing", e);
      setDsBtn("error", "❌ خطأ");
      showToast(e.message || "فشل في تحديث حالة مشاركة البيانات", false);
      setTimeout(() => {
        setDsBtn(null, "🔒 مشاركة البيانات");
        dsBtn.disabled = false;
      }, 2500);
    }
  });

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
      if (String(detail).includes("MFA_PROTECTED_ENDPOINT")) {
        throw new Error("يتطلب تحقق إضافي (MFA) — نفّذ الإيقاف يدوياً من موقع Starlink");
      }
      throw new Error("فشل الإيقاف المؤقت");
    }
    return {
      effectiveDate: json && json.content ? fmtShortDate(json.content) : "",
    };
  };

  const runPauseSubscriptionFlow = async () => {
    const sl = findServiceLineId();
    if (!sl) throw new Error("لم يتم العثور على Service Line — افتح صفحة الاشتراك أولاً");

    return { paused: true, ...(await pauseSubscription(sl)) };
  };

  pauseBtn.addEventListener("click", async () => {
    if (pauseBtn.disabled || pauseBtn.classList.contains("slrc-loading")) return;
    pauseBtn.disabled = true;
    setPauseBtn("loading", "⏳ جاري الإيقاف...");
    try {
      const { effectiveDate } = await runPauseSubscriptionFlow();
      setPauseBtn("success", "✅ تم الإيقاف");
      showToast(
        effectiveDate ? `تم إيقاف الخدمة، تاريخ الانتهاء: ${effectiveDate}` : "تم إيقاف الخدمة بنجاح",
        true,
      );
      setTimeout(() => {
        setPauseBtn(null, "⏸️ إيقاف مؤقت");
        pauseBtn.disabled = false;
      }, 3000);
    } catch (e) {
      console.error("[Ops Report] pause subscription", e);
      setPauseBtn("error", "❌ خطأ");
      showToast(e.message || "فشل الإيقاف المؤقت", false);
      setTimeout(() => {
        setPauseBtn(null, "⏸️ إيقاف مؤقت");
        pauseBtn.disabled = false;
      }, 3000);
    }
  });

  // ---------- Do-All Button ----------
  //
  // TODO(owner, ~2026-08-28): move this delivery server-side.
  //
  // The token below is a real credential sitting in a file that ships unpacked
  // to every employee, so anyone who opens the folder can post to the group as
  // this bot. That is understood and accepted as a TEMPORARY state: the bot is
  // being redesigned and integrated with LEVANT within days, and building an
  // authenticated relay first (pairing, an ability, an endpoint, rate limits,
  // an audit action) would have blocked shipping for a change that is about to
  // be replaced anyway.
  //
  // When that work lands: the extension calls LEVANT with a token minted for
  // one person and revocable per person, LEVANT holds the bot credential, and
  // this constant disappears. Until then the exposure is real — see
  // .claude/rules/chrome-extension.md, "No secrets in a sideloaded client".
  //
  // Sending is USER-INITIATED ONLY. Nothing here runs on mount, on navigation
  // or on a timer; the only caller is the click handler below.

  /*
   * The credential is GONE from this file, and nothing here talks to Telegram.
   *
   * This used to hold a live bot token as a literal and POST straight to
   * `api.telegram.org`. The package ships unpacked, so every employee who
   * installed it had that credential in plaintext on disk and could post to the
   * operations group as the bot. Deleting the constant does not un-leak it —
   * the value is in this repository's history and on every install — so the
   * token itself must be revoked in BotFather (an open item in
   * docs/project/OPERATIONS.md).
   *
   * The replacement already exists and already ships: the unified extension
   * sends its report to LEVANT over a pairing token minted for one named
   * person, and LEVANT holds the bot credential with the chat and thread as
   * server configuration (`POST /api/starlink/operations/report`). A
   * destination the client could name would let any installer post company
   * operations into any chat the bot can reach, so it is not a parameter.
   *
   * This build keeps the on-page automation and drops only the send. Sending
   * moved to the unified extension; there is no pairing bridge here to route it
   * through, and adding one would rebuild what already works.
   */
  const sendTelegramReport = async () => {
    throw new Error(
      "إرسال التقرير انتقل إلى إضافة LEVANT الموحّدة. هذه النسخة لم تعد ترسل.",
    );
  };

  allBtn.addEventListener("click", async () => {
    if (allBtn.disabled || allBtn.classList.contains("slrc-loading")) return;
    allBtn.disabled = true;
    setAllBtn("loading", "⏳ جاري التنفيذ...");

    const errors = [];
    let billingOk = false;
    let dsOk = false;
    let report = "";

    // 1) Billing contact (CRITICAL — telegram only fires if this succeeds)
    try {
      const { created, chosen, existingBg } = await runBillingFlow();
      if (created) {
        billingOk = true;
        showToast(`✅ تم إنشاء حساب الفوترة: ${chosen.email}`, true);
      } else if (existingBg) {
        billingOk = true;
        showToast("✓ يوجد حساب فوترة مسبقاً", true);
      } else {
        billingOk = true;
      }
    } catch (e) {
      console.error("[Ops Report] all → billing", e);
      errors.push(`حساب الفوترة: ${e.message}`);
    }

    // 2) Data sharing
    try {
      await runDataSharingFlow();
      dsOk = true;
    } catch (e) {
      console.error("[Ops Report] all → data sharing", e);
      errors.push(`مشاركة البيانات: ${e.message}`);
    }

    // 3) Build report AFTER billing+ds so it reflects the new state
    try {
      report = await buildReport();
    } catch (e) {
      console.error("[Ops Report] all → report", e);
      errors.push(`التقرير: ${e.message}`);
    }

    // 4) Copy to clipboard regardless
    if (report) {
      try { await copyToClipboard(report); } catch {}
    }

    // 5) Telegram — only if billing succeeded AND we have a report
    let telegramOk = false;
    let telegramFailure = "";
    if (!billingOk) {
      telegramFailure = "فشل حساب الفوترة";
    } else if (!report) {
      telegramFailure = "فشل بناء التقرير";
    } else {
      try {
        await sendTelegramReport(report);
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

    const opsDone = billingOk && dsOk && report;

    // 6) Final state
    if (opsDone && telegramOk) {
      setAllBtn("success", "✅ تم الكل + أُرسل التقرير");
      showToast("تم تنفيذ جميع العمليات وإرسال التقرير", true);
    } else if (opsDone) {
      /*
       * The operations LANDED. Only delivery did not.
       *
       * Said in those words on purpose: this is the one state where pressing
       * the button again would repeat work that already succeeded. The report
       * is on the clipboard from step 4, so the operator pastes it into the
       * group — that is the retry, and it costs nothing. 📋 التقرير rebuilds
       * and re-copies it without touching the account either.
       */
      setAllBtn("error", "⚠️ تم التنفيذ — لم يُرسل");
      showToast(
        `نُفّذت العمليات بنجاح ولم يُرسل التقرير (${telegramFailure}). التقرير منسوخ — الصقه في المجموعة. لا تُعد الضغط.`,
        false,
      );
    } else {
      setAllBtn("error", "❌ فشل جزئي");
      showToast(errors.join(" | ") || "فشل غير معروف", false);
    }

    setTimeout(() => {
      setAllBtn(null, "⚡ تنفيذ الكل + إرسال التقرير");
      allBtn.disabled = false;
    }, 3500);
  });
})();
