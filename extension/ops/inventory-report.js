/*
 * «تقرير الجرد» — one bounded, versioned inventory report for one signed-in
 * Starlink account, read in one click and handed to Hermes as JSON.
 *
 * ## Reads only, through injected doors
 *
 * `collect(io)` is handed read functions and nothing else — the account-line
 * LIST (already normalized by `OPS_PROVIDER_SNAPSHOT.listServiceLines`), the
 * raw per-line GET, a roam GET, an obligations GET, a billing GET, a fixed
 * ticket-query POST, and a ticket-detail GET. Nothing here builds a request or
 * touches the DOM, so it cannot write to a customer's line, submit a ticket,
 * mark one read, or log out. `ops.js` owns the doors; this file only asks.
 *
 * ## The list is identifiers; the detail is the record
 *
 * `listServiceLines` returns NORMALIZED rows (`service_line_id`,
 * `account_reference_id`, …) — not the raw provider entry. So the report does
 * NOT shape those rows; it takes each `service_line_id`, reads the raw
 * `GET …/service-line/{sl}` through `getServiceLine`, and shapes THAT. A line
 * whose raw read fails is kept as `unavailable`, never dropped.
 *
 * ## One account, bound to the API, confirmed twice
 *
 * The pinned account (from the URL / session) is only a CLAIM. Every owner the
 * API actually reports — each list row's `account_reference_id`, each raw
 * detail's `accountReferenceId`, each obligation's and ticket's `accountNumber`
 * — must equal it. Any mismatch fails CLOSED: the report is marked
 * `account_mismatch` and carries no findings, so a stale URL can never present
 * one account's lines as another's. The account is read again at the end; a
 * change withholds everything.
 *
 * ## "Could not read" is never "empty"; a truncated read is never "complete"
 *
 * Every source carries `ok` / `empty` / `unavailable` / `error`. A failed read
 * is `unavailable`/`error`, never `empty`. When a bound is reached without a
 * proven final page (service-line cap, ticket page ceiling, recent/obligation
 * slice), the source is `unavailable` and a `truncated` flag is set, so the
 * action never reports `complete` over discarded results.
 *
 * Pure: no DOM, no browser-extension APIs, no network of its own — it is
 * handed its reads. Executed under Node by `tests/Support/ops-inventory-report.mjs`.
 */
(() => {
  /** Matches the version Hermes and the recorder branch on; a bump is a contract change. */
  const REPORT_VERSION = 1;

  /** A ticket is "recent" when it was created, or last commented on, within this rolling window. */
  const RECENT_TICKET_DAYS = 20;
  const MS_PER_DAY = 86400000;

  // Bounds — a report is finite whatever the account holds. Reaching one is
  // reported (truncated + unavailable), never passed off as the whole.
  const MAX_SERVICE_LINES = 25;
  const MAX_TICKET_PAGES = 20;
  const TICKET_PAGE_LIMIT = 25;
  const MAX_RECENT_TICKETS = 25;
  const MAX_OBLIGATIONS = 25;
  const EXCERPT_MAX = 280;
  const SUBJECT_MAX = 200;
  const DESCRIPTION_MAX = 280;

  const STATUS = Object.freeze({ OK: 'ok', EMPTY: 'empty', UNAVAILABLE: 'unavailable', ERROR: 'error' });

  // ---- helpers (self-contained, so the module tests without its neighbours) ----

  const isObject = (v) => v !== null && typeof v === 'object';
  const content = (payload) => (isObject(payload) && 'content' in payload ? payload.content : undefined);

  const text = (value, max = 255) => {
    if (typeof value !== 'string') return null;
    const trimmed = value.replace(/<[^>]*>/g, ' ').replace(/\s+/g, ' ').trim();
    if (trimmed === '') return null;
    return trimmed.length > max ? trimmed.slice(0, max) : trimmed;
  };
  const number = (value) => (typeof value === 'number' && Number.isFinite(value) ? value : null);
  const integer = (value) => (Number.isInteger(value) ? value : null);
  const flag = (value) => (typeof value === 'boolean' ? value : null);
  const regionCode = (value) => (typeof value === 'string' && /^[A-Za-z]{2,10}$/.test(value.trim()) ? value.trim() : null);

  /** A provider instant as a UTC ISO string, or null — every report time is explicit UTC. */
  const instant = (value) => {
    if (typeof value !== 'string' || value.trim() === '') return null;
    const ms = Date.parse(/[zZ]|[+-]\d{2}:?\d{2}$/.test(value) ? value : value + 'Z');
    return Number.isNaN(ms) ? null : new Date(ms).toISOString();
  };
  const instantMs = (iso) => (iso ? Date.parse(iso) : NaN);

  /** Account identity equality — trimmed, case-insensitive; a blank is not an owner. */
  const accountEquals = (a, b) =>
    typeof a === 'string' && typeof b === 'string' && a.trim() !== '' && b.trim() !== '' &&
    a.trim().toUpperCase() === b.trim().toUpperCase();
  /** An owner the API reported that is NOT the pinned account — the fail-closed trigger. */
  const foreignOwner = (ref, pinned) => typeof ref === 'string' && ref.trim() !== '' && !accountEquals(ref, pinned);

  /**
   * A read's status from a thrown error. A timeout or a dropped connection is
   * `unavailable` — nobody knows; an HTTP refusal (401/403/404/5xx) is `error`
   * — the provider answered no. Only the status survives into the report; an
   * error's message can carry a URL, and a URL can carry a token.
   */
  function statusFromError(error) {
    const message = String((error && error.message) || '');
    const http = /HTTP (\d{3})/.exec(message);
    if (http) return { status: STATUS.ERROR, reason: 'http_' + http[1] };
    if (/timeout|timed out|aborted/i.test(message)) return { status: STATUS.UNAVAILABLE, reason: 'timeout' };
    if (error && error.name === 'TypeError') return { status: STATUS.UNAVAILABLE, reason: 'network' };
    return { status: STATUS.UNAVAILABLE, reason: 'unreadable' };
  }

  // ---- parsers (pure) ------------------------------------------------------

  /**
   * One service line, from its RAW detail entry (the `content` of
   * `GET …/service-line/{sl}`, same shape as a list element's content) —
   * identity, devices, plan and subscription state. The provider's
   * `serialNumber` is the KIT; the dish is `dishSerialNumber`. An absent field
   * is null.
   */
  function serviceLineSummary(entry) {
    if (!isObject(entry)) return null;
    const sl = text(entry.serviceLineNumber, 64);
    if (!sl) return null;
    const addr = isObject(entry.serviceAddress) ? entry.serviceAddress : null;
    const sub = isObject(entry.subscription) ? entry.subscription : null;
    const terminals = Array.isArray(entry.userTerminals) ? entry.userTerminals.filter(isObject) : [];
    return {
      service_line_number: sl,
      display_name: text(entry.displayName, 120) || text(entry.nickname, 120),
      account_reference_id: text(entry.accountReferenceId, 64),
      status_code: integer(entry.status),
      network_status_code: integer(entry.networkStatus),
      region: addr ? text(addr.region, 80) : null,
      region_code: addr ? regionCode(addr.regionCode) : null,
      service_address: addr ? text(addr.formattedAddress, 300) : null,
      devices: terminals.slice(0, 8).map((t) => ({
        user_terminal_id: text(t.userTerminalId, 64),
        dish_serial_number: text(t.dishSerialNumber, 64),
        kit_serial_number: text(t.serialNumber, 64),
        active: flag(t.active),
        offline: flag(t.isOffline),
      })),
      subscription: sub ? {
        product_id: text(sub.productId, 128),
        product_description: text(sub.productDescription, 255),
        subscription_class: text(sub.subscriptionClass, 40),
        start_date: instant(sub.startDate),
        end_date: instant(sub.endDate),
        active: flag(sub.active),
        is_paused: flag(sub.isPaused),
        is_suspended: flag(sub.isSuspended),
        is_standby: flag(sub.isStandby),
        can_change_service: flag(sub.canChangeService),
      } : null,
    };
  }

  /** The billing document's own owner (`customerAccountId`), or null — for binding. */
  function billingOwner(payload) {
    const raw = content(payload);
    const c = Array.isArray(raw) ? raw[0] : isObject(raw) && Array.isArray(raw.results) ? raw.results[0] : raw;
    return isObject(c) && typeof c.customerAccountId === 'string' ? c.customerAccountId : null;
  }

  /**
   * The billing period the provider publishes: it starts on `previousDueDate`
   * and the next payment is due `nextDueDate`. The document is scoped by the
   * session's selected account; the OWNER is bound separately in `collect` and
   * a foreign one fails the whole report closed, so this only shapes.
   */
  function billingPeriod(payload) {
    const raw = content(payload);
    const c = Array.isArray(raw) ? raw[0] : isObject(raw) && Array.isArray(raw.results) ? raw.results[0] : raw;
    if (!isObject(c)) return null;
    const day = c.billingDayOfMonth;
    return {
      previous_due_date: instant(c.previousDueDate),
      next_due_date: instant(c.nextDueDate),
      billing_day_of_month: Number.isInteger(day) && day >= 1 && day <= 31 ? day : null,
    };
  }

  /**
   * The roam/travel restriction the provider reports for one line. `content`
   * null means the provider reported NO restriction (an `empty` source, not a
   * failure). `days_remaining` is derived from what was reported
   * (`allowance - used`) and may be negative — an over-use — never invented
   * when the allowance was not reported. `result` is the provider's own enum,
   * not reduced to a single "roaming" meaning.
   */
  function roamRestriction(payload) {
    const c = content(payload);
    if (!isObject(c)) return { reported: false };
    const used = number(c.travelAllowanceDaysUsed);
    const allowance = number(c.internationalTravelAllowanceDays);
    return {
      reported: true,
      result: text(c.result, 60),
      current_region_code: regionCode(c.currentRegionCode),
      days_used: used,
      allowance_days: allowance,
      days_remaining: used !== null && allowance !== null ? allowance - used : null,
      regulatory_limit_days: number(c.regulatoryRestrictionLimitDays),
      check_again_in_days: number(c.checkAgainInDays),
      notification_type: text(c.notificationType, 60),
    };
  }

  const isRoamViolation = (roam) => Boolean(roam && roam.reported && typeof roam.result === 'string' && /violat/i.test(roam.result));
  const isRoamPending = (roam) => Boolean(roam && roam.reported && typeof roam.result === 'string' && /pending/i.test(roam.result));

  /**
   * Every registration/verification obligation the provider reports, each kept
   * whole: its state, the configuration type NUMBER and region code as given,
   * the deadline, and whether it restricts the account. No type number is
   * given a name; both a completed global obligation and a required regional
   * one survive, independently. `owner_mismatch` is set when a row names a
   * different account than the pinned one (the fail-closed trigger), and
   * `truncated` when more rows were reported than the bound keeps.
   */
  function obligations(payload, accountNumber = null) {
    const c = content(payload);
    if (!Array.isArray(c)) return { reported: false, items: [], truncated: false, owner_mismatch: false };
    const rows = c.filter(isObject);
    const ownerMismatch = accountNumber ? rows.some((o) => foreignOwner(o.accountNumber, accountNumber)) : false;
    const truncated = rows.length > MAX_OBLIGATIONS;
    const items = rows.slice(0, MAX_OBLIGATIONS).map((o) => {
      const config = isObject(o.configuration) ? o.configuration : null;
      return {
        state: text(o.verificationState, 40),
        configuration_type: config ? integer(config.configurationType) : null,
        region_code: config ? regionCode(config.regionCode) : null,
        deadline: instant(o.verificationDeadlineDate),
        expiry: instant(o.verificationExpiryDate),
        is_restricted: o.isRestricted === true,
      };
    });
    return { reported: true, items, truncated, owner_mismatch: ownerMismatch };
  }

  const INCOMPLETE_OBLIGATION = new Set(['required', 'pending', 'inprogress', 'in_progress', 'incomplete', 'submitted', 'review', 'inreview', 'rejected', 'failed', 'actionrequired']);
  function obligationIncomplete(item) {
    if (!item) return false;
    if (item.is_restricted) return true;
    if (typeof item.state !== 'string') return false;
    return INCOMPLETE_OBLIGATION.has(item.state.toLowerCase().replace(/[\s_-]/g, ''));
  }

  /**
   * One ticket from a list row — enough to decide recency without its detail.
   * `recent` is true when the ticket was CREATED within the window, or last
   * COMMENTED within it; `kind` distinguishes a brand-new ticket from an older
   * one that just received a comment. `account_number` is carried so the owner
   * can be bound. All times explicit UTC.
   */
  function ticketRow(raw, now) {
    if (!isObject(raw)) return null;
    const ref = text(raw.referenceId, 64);
    if (!ref) return null;
    const created = instant(raw.createdDate);
    const lastComment = instant(raw.lastCommentDate);
    const cutoff = now - RECENT_TICKET_DAYS * MS_PER_DAY;
    const createdRecent = created !== null && instantMs(created) >= cutoff;
    const commentRecent = lastComment !== null && instantMs(lastComment) >= cutoff;
    return {
      reference_id: ref,
      account_number: typeof raw.accountNumber === 'string' ? raw.accountNumber : null,
      subject: text(raw.subject, SUBJECT_MAX),
      status_code: integer(raw.status),
      priority_code: integer(raw.priority),
      type_code: integer(raw.type),
      created_date: created,
      modified_date: instant(raw.modifiedDate),
      last_comment_date: lastComment,
      closed_date: instant(raw.closedDate),
      has_unread_messages: flag(raw.hasUnreadMessages),
      recent: createdRecent || commentRecent,
      kind: createdRecent ? 'new' : commentRecent ? 'recent_comment' : 'older',
    };
  }

  /**
   * The latest substantive comment of a ticket, from its detail document — a
   * short bounded excerpt, plus whether the last comment came from an agent. A
   * comment is a real message in `comments[]`; the read/unread marker is a
   * different field and is never touched. Returns null when the detail is
   * MALFORMED (no readable content object) — the caller then reports the
   * detail as `unavailable`, never as a successful empty excerpt.
   */
  function ticketDetailExcerpt(payload) {
    const c = content(payload);
    if (!isObject(c)) return null;
    const comments = Array.isArray(c.comments) ? c.comments.filter(isObject) : [];
    const dated = comments
      .map((cm) => ({ when: instant(cm.createdDate), body: text(cm.text, EXCERPT_MAX), agent: isObject(cm.createdByUser) ? flag(cm.createdByUser.isAgent) : null }))
      .filter((cm) => cm.when !== null)
      .sort((a, b) => instantMs(b.when) - instantMs(a.when));
    const latest = dated.length > 0 ? dated[0] : null;
    return {
      status: latest ? STATUS.OK : STATUS.EMPTY,
      description: text(c.description, DESCRIPTION_MAX),
      last_comment_date: instant(c.lastCommentDate) || (latest ? latest.when : null),
      last_comment_from_agent: latest ? latest.agent : null,
      last_comment_excerpt: latest ? latest.body : null,
      comment_count: comments.length,
    };
  }

  // ---- source wrapper ------------------------------------------------------

  async function readSource(fn, parse, emptyWhen) {
    try {
      const payload = await fn();
      const value = parse ? parse(payload) : payload;
      const empty = emptyWhen ? emptyWhen(value, payload) : (value === null || value === undefined);
      return { status: empty ? STATUS.EMPTY : STATUS.OK, value: empty ? null : value };
    } catch (error) {
      const e = statusFromError(error);
      return { status: e.status, reason: e.reason, value: null };
    }
  }

  /**
   * One line's subscription/data-block evidence (additive; the basic report is
   * unaffected by it). The data pool is read only when the line names one; the
   * change-options OFFERS are read only when `io.changeOptionsEnabled` is set
   * (default off — one extra GET per line is not added to every inventory run).
   * A failed enrichment read is recorded inside the section as a status, never
   * raised into `report.sources` — so it cannot pull the basic report to
   * `partial`. Returns undefined when the evidence module is not present, so
   * the section is simply omitted rather than invented.
   */
  async function collectSubscriptionEvidence(io, raw, observedAt) {
    const SE = globalThis.OPS_SUBSCRIPTION_EVIDENCE;
    if (!SE || typeof SE.build !== 'function') return undefined;
    const subscription = isObject(raw) && isObject(raw.subscription) ? raw.subscription : null;
    const poolId = SE.poolIdOf(subscription);

    let dataPoolPayload = null;
    let dataPoolStatus = null;
    if (poolId) {
      if (typeof io.getDataPool !== 'function') dataPoolStatus = { status: STATUS.UNAVAILABLE, reason: 'data_pool_not_read' };
      else { try { dataPoolPayload = await io.getDataPool(poolId); } catch (error) { dataPoolStatus = statusFromError(error); } }
    }

    let changeOptionsPayload = null;
    let changeOptionsStatus = { status: 'not_collected' };
    if (io.changeOptionsEnabled && typeof io.getChangeOptions === 'function') {
      try { changeOptionsPayload = await io.getChangeOptions(text(raw.serviceLineNumber, 64)); changeOptionsStatus = { status: STATUS.OK }; }
      catch (error) { changeOptionsStatus = statusFromError(error); }
    }

    return SE.build({ subscription, poolId, dataPoolPayload, dataPoolStatus, changeOptionsPayload, changeOptionsStatus, observedAt });
  }

  // How old the dish's last telemetry may be before it is "the last we heard",
  // not "now" — the diagnostics report's own bound (1359: 72 hours silent).
  const TELEMETRY_FRESH_MS = 6 * 60 * 60 * 1000;
  // Starlink's `disabled_*` dish-alert family: the network is holding the
  // dish back (M1951's `disabled_account_disabled`, a roam restriction's
  // `disabled_roam_restricted`). Matched by the alert NAME the answer carries.
  const DISABLING_ALERT = /^disabled_/;

  /**
   * The line's dish as Starlink's telemetry cache last saw it (owner,
   * 2026-11-20: the inventory must catch every problem, the device's active
   * alerts among them). The same read the diagnostics report and the device
   * card make — `io.getTelemetry` is ops.js's one telemetry-cache door — and
   * the same parsers (`OPS_PROVIDER_READS`). Additive, like the subscription
   * evidence: its status lives inside the section and never in
   * `report.sources`, so a failed read cannot pull the report to `partial`.
   * Returns undefined when the door or the parsers are not there.
   */
  async function collectDeviceTelemetry(io, raw, now) {
    const PR = globalThis.OPS_PROVIDER_READS;
    if (typeof io.getTelemetry !== 'function' || !PR || typeof PR.telemetryDevices !== 'function' || typeof PR.telemetry !== 'function') return undefined;
    const devices = PR.telemetryDevices(raw);
    // No single selected terminal on the line: nothing to ask about.
    if (!devices || !devices.dish) return { status: 'no_device' };
    let parsed;
    try { parsed = PR.telemetry(await io.getTelemetry([devices.dish].concat(devices.routers || [])), devices); }
    catch (error) { return { ...statusFromError(error), device_id: devices.dish }; }
    // The line named this dish, so an answer without it is "could not read
    // the device" — never "no alerts".
    if (!parsed || !parsed.dish) return { status: STATUS.UNAVAILABLE, device_id: devices.dish };
    const dish = parsed.dish;
    const reportedAt = typeof dish.reportedAt === 'string' ? dish.reportedAt : null;
    const keys = Array.isArray(dish.alertKeys) ? dish.alertKeys.slice(0, 20) : null;
    return {
      status: STATUS.OK,
      device_id: devices.dish,
      reported_at: reportedAt,
      fresh: reportedAt === null ? null : now - Date.parse(reportedAt) <= TELEMETRY_FRESH_MS,
      alert_keys: keys,
      disabling_alerts: keys ? keys.filter((k) => DISABLING_ALERT.test(k)) : null,
      rate_limited: typeof dish.rateLimited === 'boolean' ? dish.rateLimited : null,
      uptime_s: number(dish.uptimeS),
      obstruction_pct: number(dish.obstructionPct),
      software: text(dish.software, 60),
    };
  }

  /**
   * The account's active suspension categories — the read diagnostics makes
   * (`io.getSuspensions`, a GET). Additive and account-level; its status lives
   * in the section, never in `report.sources`. Returns undefined without the
   * door or the parser.
   */
  async function collectSuspensions(io) {
    const PR = globalThis.OPS_PROVIDER_READS;
    if (typeof io.getSuspensions !== 'function' || !PR || typeof PR.suspensions !== 'function') return undefined;
    let items;
    try { items = PR.suspensions(await io.getSuspensions()); }
    catch (error) { return { ...statusFromError(error), items: [] }; }
    if (!Array.isArray(items)) return { status: STATUS.UNAVAILABLE, items: [] };
    return { status: items.length ? STATUS.OK : STATUS.EMPTY, items: items.slice(0, 10) };
  }

  // ---- orchestrator --------------------------------------------------------

  async function collect(io) {
    const now = Number.isFinite(io.now) ? io.now : Date.now();
    const generatedAt = new Date(now).toISOString();
    const accountBefore = io.accountNumberBefore || null;

    const report = {
      report_version: REPORT_VERSION,
      generated_at: generatedAt,
      extension_version: io.extensionVersion || null,
      account: {
        account_number: accountBefore,
        signed_in_logins: Array.isArray(io.logins) ? io.logins.slice(0, 5) : [],
        account_changed: false,
      },
      service_lines: [],
      service_lines_truncated: false,
      obligations: { status: STATUS.UNAVAILABLE, items: [], truncated: false },
      tickets: { status: STATUS.UNAVAILABLE, recent_days: RECENT_TICKET_DAYS, total_count: null, truncated: false, recent: [] },
      sources: {},
      exceptions: [],
    };

    // A withheld report carries NO account-scoped data — not a half-read set,
    // and not identity evidence (the billing period, the signed-in logins)
    // gathered before the mismatch was discovered. Only the pinned account
    // number it was attempted for, and the reason, remain.
    const withhold = (kind, detail) => {
      report.account.account_changed = true;
      report.account.billing_period = null;
      report.account.signed_in_logins = [];
      report.service_lines = [];
      report.service_lines_truncated = false;
      report.obligations = { status: STATUS.UNAVAILABLE, items: [], truncated: false };
      report.tickets = { status: STATUS.UNAVAILABLE, recent_days: RECENT_TICKET_DAYS, total_count: null, truncated: false, recent: [] };
      delete report.account_suspensions;
      report.exceptions = [{ kind, detail }];
      return report;
    };

    if (!accountBefore) {
      report.sources.account = STATUS.ERROR;
      return withhold('account_unresolved', 'the signed-in account could not be confirmed');
    }

    // ---- service lines: list (normalized ids) → raw detail per line ----
    let list;
    try { list = await io.listServiceLines(); } catch (error) { list = { ok: false, reason: statusFromError(error).reason }; }
    if (!list || !list.ok) {
      report.sources.service_lines = STATUS.ERROR;
    } else {
      const normalized = Array.isArray(list.lines) ? list.lines : [];
      // Bind: a list row owned by another account means the session moved.
      if (normalized.some((l) => foreignOwner(l.account_reference_id, accountBefore))) {
        return withhold('account_mismatch', 'a service line in the list belongs to a different account');
      }
      const truncated = normalized.length > MAX_SERVICE_LINES;
      const chosen = normalized.slice(0, MAX_SERVICE_LINES);
      let anyLineUnavailable = false;
      for (const nl of chosen) {
        const sl = nl && typeof nl.service_line_id === 'string' ? nl.service_line_id : null;
        if (!sl) { anyLineUnavailable = true; continue; }
        let raw = null;
        let readStatus = STATUS.OK;
        let reason;
        try {
          raw = content(await io.getServiceLine(sl));
        } catch (error) { const e = statusFromError(error); readStatus = e.status; reason = e.reason; }
        if (readStatus === STATUS.OK) {
          if (!isObject(raw)) { readStatus = STATUS.UNAVAILABLE; }
          else if (text(raw.serviceLineNumber, 64) !== sl) {
            return withhold('line_identity_mismatch', 'a service-line detail did not match the requested line');
          } else if (foreignOwner(raw.accountReferenceId, accountBefore)) {
            return withhold('account_mismatch', 'a service-line detail belongs to a different account');
          }
        }
        if (readStatus === STATUS.OK) {
          const summary = serviceLineSummary(raw);
          const roam = await readSource(() => io.getRoam(sl), roamRestriction, (v) => !v || v.reported === false);
          const evidence = await collectSubscriptionEvidence(io, raw, generatedAt);
          const telemetry = await collectDeviceTelemetry(io, raw, now);
          report.service_lines.push({
            ...summary,
            read_status: STATUS.OK,
            roam: { status: roam.status, ...(roam.reason ? { reason: roam.reason } : {}), value: roam.value },
            ...(evidence ? { subscription_evidence: evidence } : {}),
            ...(telemetry ? { device_telemetry: telemetry } : {}),
          });
        } else {
          anyLineUnavailable = true;
          report.service_lines.push({ service_line_number: sl, read_status: readStatus, ...(reason ? { reason } : {}), roam: null });
        }
      }
      report.service_lines_truncated = truncated;
      report.sources.service_lines = (list.complete && !truncated && !anyLineUnavailable) ? STATUS.OK : STATUS.UNAVAILABLE;
    }

    // ---- account-level: obligations (bound) ----
    const obl = await readSource(() => io.getObligations(), (p) => obligations(p, accountBefore), (v) => !v || v.reported === false || v.items.length === 0);
    if (obl.value && obl.value.owner_mismatch) {
      return withhold('account_mismatch', 'an obligation record belongs to a different account');
    }
    report.obligations = {
      status: obl.value && obl.value.truncated ? STATUS.UNAVAILABLE : obl.status,
      ...(obl.reason ? { reason: obl.reason } : {}),
      items: obl.value ? obl.value.items : [],
      truncated: obl.value ? obl.value.truncated : false,
    };
    report.sources.obligations = report.obligations.status;

    // ---- account-level: billing period (owner bound, fail closed) ----
    let bill;
    try {
      const billPayload = await io.getBilling();
      // A valid billing answer for ANOTHER account is account mixing, not an
      // empty read — withhold rather than let other sources read `complete`.
      if (foreignOwner(billingOwner(billPayload), accountBefore)) {
        return withhold('account_mismatch', 'the billing document belongs to a different account');
      }
      const value = billingPeriod(billPayload);
      bill = { status: value ? STATUS.OK : STATUS.EMPTY, value };
    } catch (error) {
      bill = { status: statusFromError(error).status, value: null };
    }
    report.account.billing_period = bill.value;
    report.sources.billing = bill.status;

    const suspensions = await collectSuspensions(io);
    if (suspensions) report.account_suspensions = suspensions;

    // ---- tickets (bound) ----
    const tickets = await collectTickets(io, now, accountBefore);
    if (tickets.owner_mismatch) {
      return withhold('account_mismatch', 'a support ticket belongs to a different account');
    }
    delete tickets.owner_mismatch;
    report.tickets = tickets;
    report.sources.tickets = tickets.status;

    // ---- confirm the account did not change under the report ----
    let accountAfter = null;
    try { accountAfter = await io.accountNumberAfter(); } catch { accountAfter = null; }
    if (!accountEquals(accountAfter, accountBefore)) {
      const out = withhold('account_changed', 'the signed-in account changed during collection; findings withheld');
      out.account.account_number_after = accountAfter;
      return out;
    }

    report.exceptions = buildExceptions(report);
    return report;
  }

  async function collectTickets(io, now, accountNumber) {
    const out = { status: STATUS.UNAVAILABLE, recent_days: RECENT_TICKET_DAYS, total_count: null, truncated: false, recent: [], owner_mismatch: false };
    const rows = [];
    let totalCount = null;
    let partial = false;
    try {
      for (let page = 0; page < MAX_TICKET_PAGES; page++) {
        const payload = await io.queryTickets(page, TICKET_PAGE_LIMIT);
        const c = content(payload);
        if (!isObject(c) || !Array.isArray(c.results)) {
          if (page === 0) { out.status = STATUS.ERROR; return out; }
          partial = true;
          break;
        }
        if (page === 0) totalCount = integer(c.totalCount);
        for (const raw of c.results) {
          if (accountNumber && isObject(raw) && foreignOwner(raw.accountNumber, accountNumber)) { out.owner_mismatch = true; return out; }
          const row = ticketRow(raw, now);
          if (row) rows.push(row);
        }
        if (c.isLastPage === true || c.results.length === 0) { out.status = STATUS.OK; break; }
        // The page ceiling was reached without a proven last page.
        if (page === MAX_TICKET_PAGES - 1) { partial = true; out.truncated = true; }
      }
    } catch (error) {
      if (rows.length === 0) { const e = statusFromError(error); out.status = e.status; out.reason = e.reason; return out; }
      partial = true;
    }
    out.total_count = totalCount;
    // A partial/truncated read is `unavailable`; a complete read of nothing is
    // `empty`; anything else read is `ok`.
    out.status = partial ? STATUS.UNAVAILABLE : (rows.length === 0 && totalCount === 0 ? STATUS.EMPTY : STATUS.OK);

    const allRecent = rows.filter((r) => r.recent);
    if (allRecent.length > MAX_RECENT_TICKETS) { out.truncated = true; out.status = STATUS.UNAVAILABLE; }
    const recent = allRecent.slice(0, MAX_RECENT_TICKETS);
    for (const row of recent) {
      let detail;
      try {
        const payload = await io.getTicket(row.reference_id);
        const c = content(payload);
        // Identity-bind the detail before its words enter the report: a detail
        // explicitly owned by ANOTHER account is account mixing (fail closed);
        // a detail whose own referenceId is not the ticket asked for is a
        // wrong/stale answer — marked inaccessible, never appended as this
        // ticket's excerpt. A missing optional owner is tolerated (not foreign).
        if (accountNumber && isObject(c) && foreignOwner(c.accountNumber, accountNumber)) {
          out.owner_mismatch = true;
          return out;
        }
        if (isObject(c) && typeof c.referenceId === 'string' && c.referenceId !== row.reference_id) {
          detail = { status: STATUS.ERROR, reason: 'reference_mismatch' };
        } else {
          detail = ticketDetailExcerpt(payload) || { status: STATUS.UNAVAILABLE };
        }
      } catch (error) {
        detail = { status: statusFromError(error).status };
      }
      out.recent.push({ ...row, detail });
    }
    return out;
  }

  /**
   * Operationally significant findings only: active geographic (roam)
   * restrictions and incomplete/restricting verification obligations. Routine
   * operational states — billing suspension, scheduled termination, firmware
   * updates, commercial-use notices — are deliberately NOT exceptions.
   */
  function buildExceptions(report) {
    const out = [];
    for (const line of report.service_lines) {
      const roam = line.roam && line.roam.value ? line.roam.value : null;
      if (isRoamViolation(roam)) {
        out.push({
          kind: 'roam_restriction_violation',
          service_line_number: line.service_line_number,
          result: roam.result,
          region_code: roam.current_region_code,
          days_used: roam.days_used,
          allowance_days: roam.allowance_days,
          days_remaining: roam.days_remaining,
        });
      } else if (isRoamPending(roam)) {
        out.push({
          kind: 'roam_restriction_pending',
          service_line_number: line.service_line_number,
          result: roam.result,
          days_used: roam.days_used,
          allowance_days: roam.allowance_days,
          check_again_in_days: roam.check_again_in_days,
        });
      }
      const t = line.device_telemetry;
      if (t && t.status === STATUS.OK) {
        if (t.disabling_alerts && t.disabling_alerts.length) {
          // A stale reading is the last we heard, not now: kept, and said.
          out.push({ kind: 'device_disabling_alert', service_line_number: line.service_line_number, device_id: t.device_id, alerts: t.disabling_alerts, reported_at: t.reported_at, current: t.fresh === true });
        }
        if (t.rate_limited === true) out.push({ kind: 'device_rate_limited', service_line_number: line.service_line_number, device_id: t.device_id, reported_at: t.reported_at });
        if (t.fresh !== true) out.push({ kind: 'device_telemetry_stale', service_line_number: line.service_line_number, device_id: t.device_id, reported_at: t.reported_at });
      }
    }
    for (const s of (report.account_suspensions && report.account_suspensions.items) || []) {
      out.push({ kind: 'account_suspension', suspension_kind: s.kind, suspension_code: s.code, text: s.text });
    }
    for (const item of report.obligations.items) {
      if (obligationIncomplete(item)) {
        out.push({
          kind: 'verification_obligation_incomplete',
          state: item.state,
          configuration_type: item.configuration_type,
          region_code: item.region_code,
          deadline: item.deadline,
          is_restricted: item.is_restricted,
        });
      }
    }
    return out;
  }

  globalThis.OPS_INVENTORY_REPORT = {
    REPORT_VERSION,
    RECENT_TICKET_DAYS,
    STATUS,
    serviceLineSummary,
    billingPeriod,
    billingOwner,
    roamRestriction,
    obligations,
    obligationIncomplete,
    ticketRow,
    ticketDetailExcerpt,
    isRoamViolation,
    isRoamPending,
    statusFromError,
    buildExceptions,
    collect,
  };
})();
