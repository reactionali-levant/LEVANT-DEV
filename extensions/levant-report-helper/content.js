(() => {
  if (window.__slrInjected) return;
  window.__slrInjected = true;

  // The team only wants this UI on /account/home — not on any other
  // /account/* sub-route. We can't tighten the manifest match alone
  // because Starlink's portal is an SPA: Chrome runs content scripts
  // once on initial load, but in-page pushState navigations do NOT
  // re-run them. So the manifest stays broad (/account/*) to catch
  // every cold load, and this script gates the UI mount/unmount on
  // pathname === '/account/home', watching pushState/replaceState
  // /popstate to follow SPA route changes.
  const ALLOWED_PATH = "/account/home";
  const onAllowedRoute = () =>
    location.pathname === ALLOWED_PATH ||
    location.pathname === ALLOWED_PATH + "/";

  // More permissive: ACC- / SL- followed by 2+ segments of alnum
  const ACC_RE = /ACC-[A-Z0-9]{2,}(?:-[A-Z0-9]+){1,5}/;
  const SL_RE = /SL-[A-Z0-9]{2,}(?:-[A-Z0-9]+){1,5}/;

  // ---------- UI ----------
  // Hamburger trigger
  const menuBtn = document.createElement("button");
  menuBtn.id = "slr-menu-btn";
  menuBtn.type = "button";
  menuBtn.textContent = EXT_STRINGS.menu_glyph_closed;
  menuBtn.title = EXT_STRINGS.menu_title;

  // Menu container
  const menu = document.createElement("div");
  menu.id = "slr-menu";

  // Action buttons (placed inside the menu)
  const btn = document.createElement("button");
  btn.id = "slr-btn";
  btn.className = "slr-menu-item";
  btn.type = "button";
  btn.textContent = EXT_STRINGS.btn_report;

  const addBtn = document.createElement("button");
  addBtn.id = "slr-add-btn";
  addBtn.className = "slr-menu-item";
  addBtn.type = "button";
  addBtn.textContent = EXT_STRINGS.btn_add_billing;

  const dsBtn = document.createElement("button");
  dsBtn.id = "slr-ds-btn";
  dsBtn.className = "slr-menu-item";
  dsBtn.type = "button";
  dsBtn.textContent = EXT_STRINGS.btn_data_sharing;

  const allBtn = document.createElement("button");
  allBtn.id = "slr-all-btn";
  allBtn.className = "slr-menu-item";
  allBtn.type = "button";
  allBtn.textContent = EXT_STRINGS.btn_run_all;

  menu.appendChild(allBtn);
  menu.appendChild(dsBtn);
  menu.appendChild(addBtn);
  menu.appendChild(btn);

  const toast = document.createElement("div");
  toast.id = "slr-toast";

  const mount = () => {
    if (!document.body) return;
    if (!document.getElementById("slr-menu-btn"))
      document.body.appendChild(menuBtn);
    if (!document.getElementById("slr-menu")) document.body.appendChild(menu);
    if (!document.getElementById("slr-toast")) document.body.appendChild(toast);
  };

  const unmount = () => {
    // Inline the close-menu logic — setMenuOpen is declared later in
    // the file and would be in its temporal dead zone if reconcileRoute
    // fires before the file finishes evaluating.
    menu.classList.remove("slr-show");
    menuBtn.classList.remove("slr-open");
    menuBtn.textContent = EXT_STRINGS.menu_glyph_closed;
    for (const el of [menuBtn, menu, toast]) {
      if (el && el.parentNode) el.parentNode.removeChild(el);
    }
  };

  /** Mount/unmount based on the current SPA route. */
  const reconcileRoute = () => {
    if (onAllowedRoute()) mount();
    else unmount();
  };

  // Initial check (DOMContentLoaded if body isn't there yet).
  if (document.body) reconcileRoute();
  else document.addEventListener("DOMContentLoaded", reconcileRoute);

  // Follow SPA route changes. The Starlink portal uses pushState /
  // replaceState for in-page navigation and never fires a real page
  // load; we monkey-patch both so reconcileRoute runs on every change.
  // popstate covers the back/forward buttons.
  const wrapHistory = (fnName) => {
    const orig = history[fnName];
    if (typeof orig !== "function" || orig.__slrWrapped) return;
    const wrapped = function () {
      const ret = orig.apply(this, arguments);
      try {
        reconcileRoute();
      } catch {
        /* noop */
      }
      return ret;
    };
    wrapped.__slrWrapped = true;
    history[fnName] = wrapped;
  };
  wrapHistory("pushState");
  wrapHistory("replaceState");
  window.addEventListener("popstate", reconcileRoute);
  // Belt-and-braces: a few apps update the URL imperatively without
  // touching pushState. Polling once a second is dirt-cheap and bounds
  // the worst-case lag at ≤1s, which is fine for a side-menu UI.
  let lastHref = location.href;
  setInterval(() => {
    if (location.href === lastHref) return;
    lastHref = location.href;
    reconcileRoute();
  }, 1000);

  // Menu open/close
  let menuOpen = false;
  const setMenuOpen = (open) => {
    menuOpen = open;
    menu.classList.toggle("slr-show", open);
    menuBtn.classList.toggle("slr-open", open);
    menuBtn.textContent = open
      ? EXT_STRINGS.menu_glyph_open
      : EXT_STRINGS.menu_glyph_closed;
  };
  menuBtn.addEventListener("click", () => setMenuOpen(!menuOpen));
  document.addEventListener("click", (e) => {
    if (!menuOpen) return;
    if (menu.contains(e.target) || menuBtn.contains(e.target)) return;
    setMenuOpen(false);
  });

  const setBtn = (state, text) => {
    btn.classList.remove("slr-loading", "slr-success", "slr-error");
    if (state) btn.classList.add(`slr-${state}`);
    btn.textContent = text;
  };

  const setAddBtn = (state, text) => {
    addBtn.classList.remove("slr-loading", "slr-success", "slr-error");
    if (state) addBtn.classList.add(`slr-${state}`);
    addBtn.textContent = text;
  };

  const setDsBtn = (state, text) => {
    dsBtn.classList.remove("slr-loading", "slr-success", "slr-error");
    if (state) dsBtn.classList.add(`slr-${state}`);
    dsBtn.textContent = text;
  };

  const showToast = (msg, ok = true) => {
    toast.textContent = msg;
    toast.style.background = ok
      ? "rgba(26,127,55,0.95)"
      : "rgba(179,36,36,0.95)";
    toast.classList.add("slr-show");
    setTimeout(() => toast.classList.remove("slr-show"), 2000);
  };

  // ---------- ID extraction ----------
  const searchEverywhere = (re) => {
    // 1. URL
    let m = location.href.match(re);
    if (m) return m[0];
    // 2. Visible text
    if (document.body) {
      m = document.body.innerText.match(re);
      if (m) return m[0];
    }
    // 3. Full HTML (scripts, attributes, hidden nodes)
    m = document.documentElement.innerHTML.match(re);
    if (m) return m[0];
    // 4. localStorage
    try {
      for (let i = 0; i < localStorage.length; i++) {
        const k = localStorage.key(i);
        const v = localStorage.getItem(k) || "";
        m = (k + " " + v).match(re);
        if (m) return m[0];
      }
    } catch {}
    // 5. sessionStorage
    try {
      for (let i = 0; i < sessionStorage.length; i++) {
        const k = sessionStorage.key(i);
        const v = sessionStorage.getItem(k) || "";
        m = (k + " " + v).match(re);
        if (m) return m[0];
      }
    } catch {}
    // 6. Cookies
    try {
      m = document.cookie.match(re);
      if (m) return m[0];
    } catch {}
    return null;
  };

  const findAccountNumber = () => searchEverywhere(ACC_RE);
  const findServiceLineId = () => searchEverywhere(SL_RE);

  // Fallback: query accounts API to get the current account number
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
      if (
        Array.isArray(c.results) &&
        c.results[0] &&
        c.results[0].accountNumber
      ) {
        return c.results[0].accountNumber;
      }
      // Search recursively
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

  // ---------- Formatters ----------
  const fmtMonthYear = (iso) => {
    const d = new Date(iso);
    if (isNaN(d)) return iso;
    const m = d.getMonth() + 1;
    const mPad = m < 10 ? m + " " : String(m);
    return EXT_STRINGS.usage_month_label(mPad, d.getFullYear());
  };

  const fmtDate = (iso) => {
    const d = new Date(iso);
    if (isNaN(d)) return iso;
    const y = d.getFullYear();
    const m = String(d.getMonth() + 1).padStart(2, "0");
    const day = String(d.getDate()).padStart(2, "0");
    return `${y}-${m}-${day}`;
  };

  const fmtGB = (n) => {
    if (n == null || isNaN(n)) return EXT_STRINGS.device_value_dash;
    return Math.round(Number(n)).toLocaleString("en-US");
  };

  // ---------- Section builders ----------
  const buildDataUsage = async (acc, sl) => {
    try {
      const j = await apiGet(
        `/api/telemetryagg/v1/data-usage/account/${encodeURIComponent(acc)}/service-line/${encodeURIComponent(sl)}/annotated`,
      );
      const cycles = (j && j.content && j.content.billingCyclesAnnotated) || [];
      if (!cycles.length) return EXT_STRINGS.usage_no_cycles;
      const sorted = [...cycles].sort(
        (a, b) => new Date(a.startDate) - new Date(b.startDate),
      );
      const now = new Date();
      const lines = sorted.map((c, i) => {
        const label = fmtMonthYear(c.startDate);
        const used =
          c.dataUsageSummaryLines &&
          c.dataUsageSummaryLines[0] &&
          c.dataUsageSummaryLines[0].consumedAmountGB;
        const isCurrent =
          i === sorted.length - 1 && c.endDate && new Date(c.endDate) >= now;
        const line = EXT_STRINGS.usage_line(label, fmtGB(used));
        return isCurrent ? `${line}${EXT_STRINGS.usage_current_tag}` : line;
      });
      return lines.join("\n");
    } catch (e) {
      console.error("[Starlink Report] data usage", e);
      return EXT_STRINGS.usage_error;
    }
  };

  const buildPaidInvoices = async () => {
    try {
      const j = await apiGet(
        `/api/webagg/v1/public/billing/invoice-balances/0?limit=10&sortOrder=2`,
      );
      const results = (j && j.content && j.content.results) || [];
      if (!results.length) return EXT_STRINGS.invoices_none;
      const sorted = [...results].sort(
        (a, b) => new Date(a.invoiceDate) - new Date(b.invoiceDate),
      );
      const statusText = (s) => {
        if (s === 1) return EXT_STRINGS.invoice_status_paid;
        if (s === 2) return EXT_STRINGS.invoice_status_cancelled;
        if (s === 3) return EXT_STRINGS.invoice_status_overdue;
        return EXT_STRINGS.invoice_status_unknown;
      };
      const fmtMoney = (n) => {
        if (n == null || isNaN(Number(n))) return EXT_STRINGS.device_value_dash;
        const num = Number(n);
        return Number.isInteger(num) ? String(num) : num.toFixed(2);
      };
      return sorted
        .map((r, i) => {
          const amount = fmtMoney(r.invoiceTotalNaturalAmount);
          const cur = r.invoiceCurrencyCode || "";
          const line = EXT_STRINGS.invoice_line(
            fmtDate(r.invoiceDate),
            amount,
            cur,
            statusText(r.status),
          );
          return i === sorted.length - 1
            ? `${line}${EXT_STRINGS.invoice_last_tag}`
            : line;
        })
        .join("\n");
    } catch (e) {
      console.error("[Starlink Report] invoices", e);
      return EXT_STRINGS.invoices_error;
    }
  };

  const buildPrivacy = async (acc) => {
    try {
      const j = await apiGet(
        `/api/accounts/v2/accounts?accountNumber=${encodeURIComponent(acc)}`,
      );
      let pref = j && j.content && j.content.dataSharingPreference;
      if (pref == null && j && j.content && Array.isArray(j.content.results)) {
        const hit = j.content.results.find(
          (r) => r.dataSharingPreference != null,
        );
        if (hit) pref = hit.dataSharingPreference;
      }
      if (pref == null) return EXT_STRINGS.privacy_missing;
      if (Number(pref) === 100) return EXT_STRINGS.privacy_must_disable;
      if (Number(pref) === 200) return EXT_STRINGS.privacy_ok;
      return String(pref);
    } catch (e) {
      console.error("[Starlink Report] privacy", e);
      return EXT_STRINGS.privacy_error;
    }
  };

  const buildDeviceInfo = async (sl) => {
    try {
      const j = await apiGet(
        `/api/webagg/v2/accounts/service-line/${encodeURIComponent(sl)}`,
      );
      const ut =
        j && j.content && Array.isArray(j.content.userTerminals)
          ? j.content.userTerminals[0]
          : null;
      const sub = (j && j.content && j.content.subscription) || {};
      const lines = [];
      const dash = EXT_STRINGS.device_value_dash;
      if (ut) {
        lines.push(EXT_STRINGS.device_terminal_id(ut.userTerminalId || dash));
        lines.push(EXT_STRINGS.device_serial(ut.serialNumber || dash));
        lines.push(EXT_STRINGS.device_dish_serial(ut.dishSerialNumber || dash));
      } else {
        lines.push(EXT_STRINGS.device_none);
      }
      lines.push(
        EXT_STRINGS.device_subscription(
          sub.active === true
            ? EXT_STRINGS.device_sub_active
            : sub.active === false
              ? EXT_STRINGS.device_sub_inactive
              : dash,
        ),
      );
      lines.push(
        EXT_STRINGS.device_suspended(
          sub.isSuspended === true
            ? EXT_STRINGS.device_suspended_yes
            : sub.isSuspended === false
              ? EXT_STRINGS.device_suspended_no
              : dash,
        ),
      );
      lines.push(
        EXT_STRINGS.device_paused(
          sub.isPaused === true
            ? EXT_STRINGS.device_paused_yes
            : sub.isPaused === false
              ? EXT_STRINGS.device_paused_no
              : dash,
        ),
      );
      return lines.join("\n");
    } catch (e) {
      console.error("[Starlink Report] device info", e);
      return EXT_STRINGS.device_error;
    }
  };

  const buildAccountName = async (acc) => {
    try {
      const j = await apiGet(
        `/api/accounts/v2/accounts?accountNumber=${encodeURIComponent(acc)}`,
      );
      const c = j && j.content;
      if (!c) return "";
      if (c.accountName) return c.accountName;
      if (Array.isArray(c.results) && c.results[0]) {
        return c.results[0].accountName || c.results[0].name || "";
      }
      return c.name || "";
    } catch {
      return "";
    }
  };

  const buildRoleCheck = async () => {
    try {
      const j = await apiGet(
        `/api/webagg/v3/accounts/contacts?page=0&limit=10`,
      );
      const list =
        (j &&
          j.content &&
          Array.isArray(j.content.results) &&
          j.content.results) ||
        [];
      const billing = list.find(
        (c) => Array.isArray(c.roles) && c.roles.includes(1004),
      );
      if (billing && billing.email)
        return EXT_STRINGS.role_found_email(billing.email);
      if (billing) return EXT_STRINGS.role_found;
      return EXT_STRINGS.role_missing;
    } catch (e) {
      console.error("[Starlink Report] role check", e);
      return EXT_STRINGS.role_error;
    }
  };

  // ---------- Main ----------
  const buildReport = async () => {
    let acc = findAccountNumber();
    const sl = findServiceLineId();

    if (!acc) acc = await fetchAccountNumberFromApi();
    if (!acc) throw new Error(EXT_STRINGS.err_account_number_missing);
    if (!sl) throw new Error(EXT_STRINGS.err_service_line_missing);

    const [accName, device, dataUsage, invoices, privacy, role] =
      await Promise.all([
        buildAccountName(acc),
        buildDeviceInfo(sl),
        buildDataUsage(acc, sl),
        buildPaidInvoices(),
        buildPrivacy(acc),
        buildRoleCheck(),
      ]);

    const lines = [
      EXT_STRINGS.report_rule_heavy,
      EXT_STRINGS.report_account_line(acc, accName),
      EXT_STRINGS.report_section_device,
      EXT_STRINGS.report_rule_light,
      device,
      EXT_STRINGS.report_billing_line(role),
      EXT_STRINGS.report_rule_heavy,
      EXT_STRINGS.report_section_data_usage,
      EXT_STRINGS.report_rule_light,
      dataUsage,
      "",
      EXT_STRINGS.report_section_invoices,
      EXT_STRINGS.report_rule_light,
      invoices,
      "",
      EXT_STRINGS.report_privacy_line(privacy),
      EXT_STRINGS.report_rule_heavy,
    ];
    return lines.join("\n");
  };

  btn.addEventListener("click", async () => {
    if (btn.classList.contains("slr-loading")) return;
    setBtn("loading", EXT_STRINGS.report_loading);
    try {
      const report = await buildReport();
      try {
        await navigator.clipboard.writeText(report);
      } catch {
        const ta = document.createElement("textarea");
        ta.value = report;
        ta.style.position = "fixed";
        ta.style.opacity = "0";
        document.body.appendChild(ta);
        ta.select();
        document.execCommand("copy");
        document.body.removeChild(ta);
      }
      setBtn("success", EXT_STRINGS.report_copied);
      showToast(EXT_STRINGS.toast_report_copied, true);
      setTimeout(() => setBtn(null, EXT_STRINGS.btn_report), 2000);
    } catch (e) {
      console.error("[Starlink Report]", e);
      setBtn("error", EXT_STRINGS.report_error);
      showToast(e.message || EXT_STRINGS.toast_report_failed, false);
      setTimeout(() => setBtn(null, EXT_STRINGS.btn_report), 2500);
    }
  });

  // ---------- Add Billing Contact (dynamic, safe) ----------
  const BILLING_DOMAIN = "shamstar.site";
  const FIXED_GIVEN_NAME = "Ahmad";
  const FIXED_PHONE = "+90 551 178 56 70";
  const FIXED_LOCALE = "en-US";
  const FIXED_ROLES = [1004];

  // Authoritative manual blocklist (full emails, lowercased).
  const BLOCKED_BILLING_EMAILS = new Set(
    [
      "bg-1",
      "bg-2",
      "bg-4",
      "bg-5",
      "bg-5-01",
      "bg-13",
      "bg-17",
      "bg-18",
      "bg-18-01",
      "bg-18-02",
      "bg-19",
      "bg-19-01",
      "bg-21",
      "bg-22",
      "bg-23",
      "bg-24",
      "bg-25",
      "bg-26",
      "bg-27",
      "bg-27-01",
      "bg-28",
      "bg-28-01",
      "bg-28-02",
    ].map((local) => `${local}@${BILLING_DOMAIN}`.toLowerCase()),
  );

  const normEmail = (e) => (e == null ? "" : String(e).trim().toLowerCase());

  const fetchBillingDay = async () => {
    const j = await apiGet("/api/webagg/v1/public/subscriptions/query?limit=1");
    // Try known shapes in order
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
      const familyName = local.toUpperCase(); // e.g. BG-24 / BG-24-03
      return {
        email,
        familyName,
        name: `${FIXED_GIVEN_NAME} ${familyName}`,
      };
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
      throw new Error(EXT_STRINGS.err_contacts_shape);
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
    // 1. Billing day
    showToast(EXT_STRINGS.toast_fetching_billing_day, true);
    let rawDay;
    try {
      rawDay = await fetchBillingDay();
    } catch {
      throw new Error(EXT_STRINGS.err_billing_day_fetch);
    }
    const day = normalizeBillingDay(rawDay);
    if (day == null) throw new Error(EXT_STRINGS.err_billing_day_invalid);

    // 2. Candidates + blocklist filter
    const candidates = buildCandidates(day);
    const chosen = pickFirstAllowed(candidates);
    if (!chosen) {
      throw new Error(EXT_STRINGS.err_no_billing_for_day(day));
    }

    // 3. Existing contacts
    showToast(EXT_STRINGS.toast_checking_contacts, true);
    let existing;
    try {
      existing = await fetchExistingContacts();
    } catch {
      throw new Error(EXT_STRINGS.err_contacts_fetch);
    }

    // 3a. Any existing bg-* contact? skip entirely
    const hasBgContact = existing.some((c) =>
      normEmail(c && c.email).startsWith("bg-"),
    );
    if (hasBgContact) {
      return { created: false, chosen, existingBg: true };
    }

    // 4. Duplicate guard
    if (contactExists(existing, chosen.email)) {
      return { created: false, chosen };
    }

    // 5. Create
    showToast(EXT_STRINGS.toast_selected_billing(chosen.email), true);
    try {
      await postBillingContact(chosen);
    } catch (e) {
      console.error("[Starlink Report] POST failed", e);
      const msg = String((e && e.message) || "");
      if (msg.includes("MFA_PROTECTED_ENDPOINT")) {
        throw new Error(EXT_STRINGS.err_billing_mfa);
      }
      // Original (raw HTTP status + body) is logged above; the user sees Arabic.
      throw new Error(EXT_STRINGS.err_billing_post);
    }
    return { created: true, chosen };
  };

  addBtn.addEventListener("click", async () => {
    if (addBtn.disabled || addBtn.classList.contains("slr-loading")) return;
    addBtn.disabled = true;
    setAddBtn("loading", EXT_STRINGS.add_loading);
    try {
      const { created, chosen, existingBg } = await runBillingFlow();
      if (created) {
        setAddBtn("success", EXT_STRINGS.add_success);
        showToast(EXT_STRINGS.toast_billing_created(chosen.email), true);
      } else if (existingBg) {
        setAddBtn("success", EXT_STRINGS.add_exists);
        showToast(EXT_STRINGS.toast_billing_exists_bg, true);
      } else {
        setAddBtn("success", EXT_STRINGS.add_exists);
        showToast(EXT_STRINGS.toast_billing_exists, true);
      }
      setTimeout(() => {
        setAddBtn(null, EXT_STRINGS.btn_add_billing);
        addBtn.disabled = false;
      }, 2000);
    } catch (e) {
      console.error("[Starlink Report] add billing", e);
      setAddBtn("error", EXT_STRINGS.add_error);
      showToast(e.message || EXT_STRINGS.toast_billing_failed, false);
      setTimeout(() => {
        setAddBtn(null, EXT_STRINGS.btn_add_billing);
        addBtn.disabled = false;
      }, 2500);
    }
  });

  // ---------- Data Sharing Flow ----------
  const fetchDataSharingPreference = async (acc) => {
    const j = await apiGet(
      `/api/accounts/v2/accounts?accountNumber=${encodeURIComponent(acc)}`,
    );
    let pref = j && j.content && j.content.dataSharingPreference;
    if (pref == null && j && j.content && Array.isArray(j.content.results)) {
      const hit = j.content.results.find(
        (r) => r.dataSharingPreference != null,
      );
      if (hit) pref = hit.dataSharingPreference;
    }
    return pref;
  };

  const updateDataSharingPreference = async () => {
    const res = await fetch(
      "/api/accounts/v1/accounts/data-sharing-preference",
      {
        method: "PUT",
        credentials: "include",
        headers: {
          "Content-Type": "application/json",
          Accept: "application/json",
        },
        body: JSON.stringify(200),
      },
    );
    if (!res.ok) {
      const text = await res.text();
      throw new Error(`HTTP ${res.status} - ${text}`);
    }
  };

  const runDataSharingFlow = async () => {
    // 1. Account number (reuse existing logic)
    let acc = findAccountNumber();
    if (!acc) acc = await fetchAccountNumberFromApi();
    if (!acc) throw new Error(EXT_STRINGS.err_ds_fetch);

    // 2. Fetch current preference
    let pref;
    try {
      pref = await fetchDataSharingPreference(acc);
    } catch {
      throw new Error(EXT_STRINGS.err_ds_fetch);
    }

    const n = Number(pref);
    if (pref == null || !Number.isFinite(n)) {
      throw new Error(EXT_STRINGS.err_ds_value_invalid);
    }

    // 3. Decide action
    if (n === 200) {
      return { updated: false };
    }
    if (n === 100) {
      try {
        await updateDataSharingPreference();
      } catch (e) {
        console.error("[Starlink Report] data-sharing PUT failed", e);
        throw new Error(EXT_STRINGS.err_ds_update);
      }
      return { updated: true };
    }
    throw new Error(EXT_STRINGS.err_ds_value_invalid);
  };

  dsBtn.addEventListener("click", async () => {
    if (dsBtn.disabled || dsBtn.classList.contains("slr-loading")) return;
    dsBtn.disabled = true;
    setDsBtn("loading", EXT_STRINGS.ds_loading);
    try {
      const { updated } = await runDataSharingFlow();
      setDsBtn("success", EXT_STRINGS.ds_success);
      if (updated) {
        showToast(EXT_STRINGS.toast_ds_updated, true);
      } else {
        showToast(EXT_STRINGS.toast_ds_already_off, true);
      }
      setTimeout(() => {
        setDsBtn(null, EXT_STRINGS.btn_data_sharing);
        dsBtn.disabled = false;
      }, 2000);
    } catch (e) {
      console.error("[Starlink Report] data sharing", e);
      setDsBtn("error", EXT_STRINGS.ds_error);
      showToast(e.message || EXT_STRINGS.toast_ds_failed, false);
      setTimeout(() => {
        setDsBtn(null, EXT_STRINGS.btn_data_sharing);
        dsBtn.disabled = false;
      }, 2500);
    }
  });

  // ---------- Do-All Button (report + billing + data sharing + Telegram) ----------
  // Telegram config — group "جرد حسابات ستار لينك", topic "الجرد"

  const setAllBtn = (state, text) => {
    allBtn.classList.remove("slr-loading", "slr-success", "slr-error");
    if (state) allBtn.classList.add(`slr-${state}`);
    allBtn.textContent = text;
  };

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
    if (allBtn.disabled || allBtn.classList.contains("slr-loading")) return;
    allBtn.disabled = true;
    setAllBtn("loading", EXT_STRINGS.all_loading);

    const errors = [];
    let billingOk = false;
    let dsOk = false;
    let report = "";

    // 1) Build the report
    try {
      report = await buildReport();
    } catch (e) {
      console.error("[Starlink Report] all → report", e);
      errors.push(EXT_STRINGS.all_err_report(e.message));
    }

    // 2) Add billing contact (CRITICAL — must succeed for Telegram to fire)
    try {
      const { created, chosen, existingBg } = await runBillingFlow();
      if (created) {
        billingOk = true;
        showToast(EXT_STRINGS.toast_all_billing_created(chosen.email), true);
      } else if (existingBg) {
        billingOk = true; // already exists is OK
        showToast(EXT_STRINGS.toast_all_billing_exists, true);
      } else {
        billingOk = true;
      }
    } catch (e) {
      console.error("[Starlink Report] all → billing", e);
      errors.push(EXT_STRINGS.all_err_billing(e.message));
      // billingOk stays false → Telegram will be skipped
    }

    // 3) Data sharing
    try {
      await runDataSharingFlow();
      dsOk = true;
    } catch (e) {
      console.error("[Starlink Report] all → data sharing", e);
      errors.push(EXT_STRINGS.all_err_data_sharing(e.message));
    }

    // 4) Copy report to clipboard (if built)
    if (report) {
      try {
        await navigator.clipboard.writeText(report);
      } catch {
        const ta = document.createElement("textarea");
        ta.value = report;
        ta.style.position = "fixed";
        ta.style.opacity = "0";
        document.body.appendChild(ta);
        ta.select();
        document.execCommand("copy");
        document.body.removeChild(ta);
      }
    }

    // 5) Telegram — ONLY if billing contact succeeded (or already existed)
    //    AND we have a report to send.
    let telegramOk = false;
    let telegramSkippedReason = "";
    if (!billingOk) {
      telegramSkippedReason = EXT_STRINGS.skip_billing_failed;
    } else if (!report) {
      telegramSkippedReason = EXT_STRINGS.skip_report_failed;
    } else {
      try {
        await sendTelegramReport(report);
        telegramOk = true;
      } catch (e) {
        console.error("[Starlink Report] all → telegram", e);
        errors.push(EXT_STRINGS.all_err_telegram(e.message));
      }
    }

    // 6) Final state
    const allGood =
      billingOk &&
      dsOk &&
      report &&
      (telegramOk || !TELEGRAM_BOT_TOKEN || !TELEGRAM_CHAT_ID);

    if (allGood && telegramOk) {
      setAllBtn("success", EXT_STRINGS.all_success);
      showToast(EXT_STRINGS.toast_all_done, true);
    } else if (allGood && !telegramOk && telegramSkippedReason) {
      setAllBtn("error", EXT_STRINGS.all_partial_no_send);
      showToast(EXT_STRINGS.toast_all_no_send(telegramSkippedReason), false);
    } else {
      setAllBtn("error", EXT_STRINGS.all_failed);
      showToast(errors.join(" | ") || EXT_STRINGS.toast_all_unknown_error, false);
    }

    setTimeout(() => {
      setAllBtn(null, EXT_STRINGS.btn_run_all);
      allBtn.disabled = false;
    }, 3500);
  });
})();
